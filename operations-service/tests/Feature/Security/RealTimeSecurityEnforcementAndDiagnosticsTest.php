<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\CheckMaintenanceMode;
use App\Models\User;
use App\Services\SharedSecurityStateReader;
use Firebase\JWT\JWT;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class RealTimeSecurityEnforcementAndDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function makeJwt(array $overrides = []): string
    {
        return JWT::encode(array_merge([
            'iss' => config('jwt.issuer', 'codebridge-auth-service'),
            'aud' => config('jwt.audience', 'codebridge-api'),
            'sub' => '801',
            'name' => 'Ops User',
            'email' => 'ops@codebridge.kh',
            'role' => 'accountant',
            'tenant_id' => '88',
            'token_use' => 'access',
            'tv' => 1,
            'iat' => time(),
            'exp' => time() + 3600,
        ], $overrides), (string) config('jwt.secret'), 'HS256');
    }

    public function test_operations_rejects_old_token_version_and_namespaced_tenant_suspension(): void
    {
        Cache::put(SharedSecurityStateReader::userKey(801), ['token_version' => 2, 'version' => 2], 300);

        $oldToken = $this->makeJwt(['tv' => 1]);
        $this->withToken($oldToken)
            ->getJson('/api/v1/expenses')
            ->assertStatus(401)
            ->assertJsonPath('code', 'SESSION_REVOKED');

        $newToken = $this->makeJwt(['tv' => 2]);
        $this->withToken($newToken)->getJson('/api/v1/expenses')->assertOk();

        Cache::put(SharedSecurityStateReader::tenantKey(88), ['status' => 'suspended', 'version' => 2], 300);
        $this->withToken($newToken)
            ->getJson('/api/v1/expenses')
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_SUSPENDED');
    }

    public function test_operations_recovers_missing_state_via_auth_http_and_fails_closed_on_outage(): void
    {
        Config::set('services.auth.verify_via_http', true);
        Config::set('services.auth.url', 'http://auth.internal/api/v1');
        Config::set('services.auth.internal_token', 'test-internal-secret');

        Http::fake([
            'http://auth.internal/api/v1/internal/security-state/user/801' => Http::sequence()
                ->push(['status' => 'success', 'data' => ['token_version' => 3, 'version' => 3]], 200)
                ->push([], 500),
            'http://auth.internal/api/v1/internal/security-state/tenant/88' => Http::sequence()
                ->push(['status' => 'success', 'data' => ['status' => 'active', 'version' => 1]], 200)
                ->push([], 500),
        ]);

        // tv=2 < recovered tv=3 -> 401 SESSION_REVOKED
        $this->withToken($this->makeJwt(['tv' => 2]))
            ->getJson('/api/v1/expenses')
            ->assertStatus(401)
            ->assertJsonPath('code', 'SESSION_REVOKED');

        // Simulate revocation store outage + authority unreachable -> fail closed 503
        Cache::flush();
        Config::set('cache.stores.revocation.enabled', true);
        Config::set('cache.stores.revocation.driver', 'nonexistent_driver');
        Cache::forgetDriver('revocation');

        $this->withToken($this->makeJwt(['tv' => 3]))
            ->getJson('/api/v1/expenses')
            ->assertStatus(503)
            ->assertJsonPath('code', 'SECURITY_STATE_UNAVAILABLE');
    }

    public function test_shared_redis_outage_uses_auth_token_version_over_populated_local_cache(): void
    {
        $this->simulateSharedRedisOutage();
        Cache::put(SharedSecurityStateReader::userKey(801), ['token_version' => 1, 'version' => 1], 300);

        Http::fake([
            'http://auth.internal/api/v1/internal/security-state/user/801' => Http::response([
                'status' => 'success',
                'data' => ['token_version' => 2, 'version' => 2],
            ]),
        ]);

        $this->withToken($this->makeJwt())
            ->getJson('/api/v1/expenses')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'SESSION_REVOKED');

        Http::assertSent(fn (Request $request) => $request->url() === 'http://auth.internal/api/v1/internal/security-state/user/801'
            && $request->hasHeader('X-Internal-Service-Token', 'test-internal-secret'));
    }

    public function test_shared_redis_and_auth_outage_rejects_a_token_even_with_populated_local_cache(): void
    {
        $this->simulateSharedRedisOutage();
        Cache::put(SharedSecurityStateReader::userKey(801), ['token_version' => 1, 'version' => 1], 300);

        Http::fake([
            'http://auth.internal/api/v1/internal/security-state/user/801' => Http::failedConnection(),
        ]);

        $this->withToken($this->makeJwt())
            ->getJson('/api/v1/expenses')
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'SECURITY_STATE_UNAVAILABLE');
    }

    public function test_shared_redis_outage_uses_auth_tenant_status_over_legacy_local_cache(): void
    {
        $this->simulateSharedRedisOutage();
        Cache::put('tenant_status:88', 'active', 300);

        Http::fake([
            'http://auth.internal/api/v1/internal/security-state/user/801' => Http::response([
                'data' => ['token_version' => 1, 'version' => 1],
            ]),
            'http://auth.internal/api/v1/internal/security-state/tenant/88' => Http::response([
                'data' => ['status' => 'suspended', 'version' => 2],
            ]),
        ]);

        $this->withToken($this->makeJwt())
            ->getJson('/api/v1/expenses')
            ->assertForbidden()
            ->assertJsonPath('code', 'TENANT_SUSPENDED');
    }

    public function test_shared_redis_outage_rejects_a_request_when_auth_cannot_verify_the_session(): void
    {
        $this->simulateSharedRedisOutage();
        $sid = (string) Str::uuid();
        Cache::put(SharedSecurityStateReader::sessionKey($sid), ['revoked' => false], 300);

        Http::fake([
            'http://auth.internal/api/v1/internal/security-state/user/801' => Http::response([
                'data' => ['token_version' => 1, 'version' => 1],
            ]),
            "http://auth.internal/api/v1/internal/security-state/session/{$sid}" => Http::failedConnection(),
        ]);

        $this->withToken($this->makeJwt(['sid' => $sid]))
            ->getJson('/api/v1/expenses')
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'SECURITY_STATE_UNAVAILABLE');
    }

    public function test_shared_redis_outage_blocks_mutations_when_auth_cannot_verify_maintenance_state(): void
    {
        $this->simulateSharedRedisOutage();
        Cache::put(CheckMaintenanceMode::CACHE_KEY, ['enabled' => false], 300);

        Http::fake([
            'http://auth.internal/api/v1/internal/security-state/maintenance/global' => Http::failedConnection(),
        ]);

        $user = User::factory()->make(['role' => 'accountant', 'tenant_id' => 88]);
        $user->id = 801;
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/expenses', [])
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'SECURITY_STATE_UNAVAILABLE');
    }

    private function simulateSharedRedisOutage(): void
    {
        Config::set('services.auth.verify_via_http', false);
        Config::set('services.auth.url', 'http://auth.internal/api/v1');
        Config::set('services.auth.internal_token', 'test-internal-secret');
        Config::set('cache.stores.revocation.enabled', true);
        Config::set('cache.stores.revocation.driver', 'unavailable-redis');

        $store = Mockery::mock(ArrayStore::class)->makePartial();
        $store->shouldReceive('get')->andThrow(new RuntimeException('Shared Redis is unavailable.'));
        Cache::extend('unavailable-redis', fn () => Cache::repository($store));

        Http::preventStrayRequests();
    }

    public function test_internal_diagnostics_metrics_requires_token_and_aggregates_24h_logs(): void
    {
        $this->getJson('/api/v1/internal/diagnostics/metrics')->assertStatus(401);

        DB::table('api_request_logs')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'request_id' => (string) Str::uuid(),
                'method' => 'POST',
                'path' => 'api/v1/sales/checkout',
                'status_code' => 200,
                'duration_ms' => 10,
                'created_at' => now()->subHour(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'request_id' => (string) Str::uuid(),
                'method' => 'POST',
                'path' => 'api/v1/sales/checkout',
                'status_code' => 502,
                'duration_ms' => 20,
                'created_at' => now()->subHours(2),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'request_id' => (string) Str::uuid(),
                'method' => 'POST',
                'path' => 'api/v1/sales/checkout',
                'status_code' => 500,
                'duration_ms' => 20,
                'created_at' => now()->subHours(30), // outside 24h
            ],
        ]);

        $res = $this->withHeaders(['X-Internal-Service-Token' => (string) config('services.auth.internal_token')])
            ->getJson('/api/v1/internal/diagnostics/metrics?prefixes=/api/v1/sales')
            ->assertOk();

        $res->assertJsonPath('data.service.name', 'operations-service');
        $res->assertJsonPath('data.service.status', 'healthy');
        $res->assertJsonPath('data.requests_24h.total', 2);
        $res->assertJsonPath('data.requests_24h.server_errors', 1);
    }
}
