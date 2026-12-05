<?php

namespace Tests\Feature\Security;

use App\Services\SharedSecurityStateReader;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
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
