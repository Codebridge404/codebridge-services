<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\Auth\UserSession;
use App\Models\Organization\Tenant;
use App\Models\Security\ApiClient;
use App\Services\JwtService;
use App\Services\SharedSecurityStateService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RealTimeSecurityStateAndDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_logout_all_increments_token_version_and_rejects_old_jwt_while_single_session_keeps_other_session(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Test Org',
            'slug' => 'test-org-'.Str::random(6),
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'admin',
            'is_active' => true,
            'token_version' => 1,
        ]);

        $client = ApiClient::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Test Client',
            'client_key' => 'client_'.Str::random(8),
            'client_type' => 'first_party',
            'is_active' => true,
        ]);

        $sid1 = (string) Str::uuid();
        $sid2 = (string) Str::uuid();
        UserSession::create([
            'uuid' => $sid1,
            'user_id' => $user->id,
            'api_client_id' => $client->id,
            'tenant_id' => $tenant->id,
            'expires_at' => now()->addDays(7),
        ]);
        UserSession::create([
            'uuid' => $sid2,
            'user_id' => $user->id,
            'api_client_id' => $client->id,
            'tenant_id' => $tenant->id,
            'expires_at' => now()->addDays(7),
        ]);

        /** @var JwtService $jwt */
        $jwt = app(JwtService::class);
        $token1 = $jwt->generateTokenForUser($user, ['sid' => $sid1]);
        $token2 = $jwt->generateTokenForUser($user, ['sid' => $sid2]);

        $claims1 = $jwt->verify($token1);
        $this->assertSame(1, $claims1['tv'] ?? null);

        // Single-session revocation revokes sid1 only; token2 stays valid and token_version stays 1
        $this->withToken($token2)
            ->deleteJson("/api/v1/auth/sessions/{$sid1}")
            ->assertOk();

        $this->assertSame(1, (int) $user->fresh()->token_version);
        $revokedSingle = $this->withToken($token1)->getJson('/api/v1/me')->assertStatus(401);
        $this->assertContains($revokedSingle->json('code'), ['SESSION_REVOKED', 'TOKEN_REVOKED']);
        $this->withToken($token2)->getJson('/api/v1/me')->assertOk();

        // Revoke-all (include_current=true) bumps token_version and invalidates token2
        $this->withToken($token2)
            ->postJson('/api/v1/auth/logout-all-devices', ['include_current' => true])
            ->assertOk()
            ->assertJsonPath('token_version', 2);

        $this->assertSame(2, (int) $user->fresh()->token_version);
        $revokedAll = $this->withToken($token2)->getJson('/api/v1/me')->assertStatus(401);
        $this->assertContains($revokedAll->json('code'), ['SESSION_REVOKED', 'TOKEN_REVOKED']);
    }

    public function test_tenant_suspension_and_reactivation_update_namespaced_state_and_enforce_403(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Suspend Target',
            'slug' => 'suspend-target-'.Str::random(6),
            'status' => 'active',
        ]);
        $client = ApiClient::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Test Client',
            'client_key' => 'client_'.Str::random(8),
            'client_type' => 'first_party',
            'is_active' => true,
        ]);
        $member = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin', 'is_active' => true]);
        $sid = (string) Str::uuid();
        UserSession::create(['uuid' => $sid, 'user_id' => $member->id, 'api_client_id' => $client->id, 'tenant_id' => $tenant->id, 'expires_at' => now()->addDays(7)]);
        $memberJwt = app(JwtService::class)->generateTokenForUser($member, ['sid' => $sid]);

        Sanctum::actingAs($superAdmin, ['*']);
        $this->postJson("/api/v1/super-admin/tenants/{$tenant->id}/suspend", ['status' => 'suspended'])
            ->assertOk()
            ->assertJsonPath('status', 'suspended')
            ->assertJsonPath('status_version', 2);

        $state = Cache::get(SharedSecurityStateService::tenantKey($tenant->id));
        $this->assertSame('suspended', $state['status'] ?? null);
        $this->assertSame(2, $state['version'] ?? null);

        // Old JWT for member is rejected with 403 TENANT_SUSPENDED
        $this->withToken($memberJwt)
            ->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_SUSPENDED');

        // Reactivate
        $this->withoutToken();
        Sanctum::actingAs($superAdmin, ['*']);
        $this->postJson("/api/v1/super-admin/tenants/{$tenant->id}/suspend", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('status_version', 3);

        $this->withToken($memberJwt)->getJson('/api/v1/me')->assertOk();
    }

    public function test_outbox_monotonic_version_rejects_stale_events_and_reconciles_pending(): void
    {
        SharedSecurityStateService::publishTenantStatus(901, 'suspended', 5);
        // Attempt stale out-of-order write with version 3
        SharedSecurityStateService::dispatchPayloadToStores('tenant', '901', 3, [
            'status' => 'active',
            'version' => 3,
        ]);

        $stored = Cache::get(SharedSecurityStateService::tenantKey(901));
        $this->assertSame('suspended', $stored['status']);
        $this->assertSame(5, $stored['version']);

        // Pending outbox reconciliation
        DB::table('security_state_outbox')->insert([
            'event_uuid' => (string) Str::uuid(),
            'entity_type' => 'tenant',
            'entity_id' => '902',
            'version' => 2,
            'payload' => json_encode(['status' => 'suspended', 'version' => 2]),
            'attempts' => 1,
            'next_retry_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res = SharedSecurityStateService::reconcilePendingOutbox();
        $this->assertSame(1, $res['dispatched']);
        $this->assertSame('suspended', Cache::get(SharedSecurityStateService::tenantKey(902))['status'] ?? null);
    }

    public function test_maintenance_mode_emits_retry_after_when_ends_at_known_and_internal_endpoint_requires_token(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        Sanctum::actingAs($superAdmin, ['*']);
        $this->putJson('/api/v1/super-admin/maintenance', [
            'enabled' => true,
            'block_mutations' => true,
            'message' => 'Scheduled upgrade',
            'ends_at' => now()->addMinutes(10)->toIso8601String(),
        ])->assertOk();

        Sanctum::actingAs($user, ['*']);
        $blocked = $this->postJson('/api/v1/auth/sessions/ping');
        $blocked->assertStatus(503)->assertJsonPath('code', 'MAINTENANCE_MODE');
        $this->assertNotNull($blocked->headers->get('Retry-After'));

        // Internal security state auth check
        $this->getJson('/api/v1/internal/security-state/maintenance/global')->assertStatus(401);
        $this->withHeaders(['X-Internal-Service-Token' => (string) config('services.internal.token')])
            ->getJson('/api/v1/internal/security-state/maintenance/global')
            ->assertOk()
            ->assertJsonPath('data.enabled', true);
    }

    public function test_module_diagnostics_auth_dependencies_cycles_metrics_and_tenant_counts(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        DB::table('platform_modules')->insert([
            [
                'id' => 'core_auth',
                'name' => 'Core Auth',
                'monogram' => 'CA',
                'category' => 'Core',
                'description' => 'Core Auth',
                'icon' => 'Shield',
                'href' => '/auth',
                'is_core' => true,
                'is_active' => true,
                'required_services' => json_encode(['auth-service']),
                'prerequisites' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'pos',
                'name' => 'POS',
                'monogram' => 'POS',
                'category' => 'Sales',
                'description' => 'POS',
                'icon' => 'Store',
                'href' => '/pos',
                'is_core' => false,
                'is_active' => true,
                'required_services' => json_encode(['auth-service', 'operations-service']),
                'prerequisites' => json_encode(['core_auth']),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Unauthenticated -> 401, Non-super-admin -> 403, Missing module -> 404
        $this->getJson('/api/v1/super-admin/platform-modules/pos/diagnostics')->assertStatus(401);
        Sanctum::actingAs($admin, ['*']);
        $this->getJson('/api/v1/super-admin/platform-modules/pos/diagnostics')->assertStatus(403);
        Sanctum::actingAs($superAdmin, ['*']);
        $this->getJson('/api/v1/super-admin/platform-modules/nonexistent/diagnostics')->assertStatus(404);

        // Dependency validation: self-dep, unknown ref, and cycle -> 422
        $this->putJson('/api/v1/super-admin/platform-modules/pos', ['prerequisites' => ['pos']])->assertStatus(422);
        $this->putJson('/api/v1/super-admin/platform-modules/pos', ['prerequisites' => ['ghost_mod']])->assertStatus(422);
        $this->putJson('/api/v1/super-admin/platform-modules/core_auth', ['prerequisites' => ['pos']])->assertStatus(422);

        // Active distinct tenant counting (deduplicate tenant_modules + enabled_modules, exclude suspended)
        $t1 = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'T1', 'slug' => 't1', 'status' => 'active', 'enabled_modules' => ['pos']]);
        $t2 = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'T2', 'slug' => 't2', 'status' => 'suspended', 'enabled_modules' => ['pos']]);
        DB::table('tenant_modules')->insert(['tenant_id' => $t1->id, 'module_id' => 'pos', 'is_active' => true]);
        DB::table('tenant_modules')->insert(['tenant_id' => $t2->id, 'module_id' => 'pos', 'is_active' => true]);

        // Operations unreachable -> unknown + partial=true + null error rate when 0 requests
        // Followed by healthy operations-service on second call
        Http::fake([
            '*/internal/diagnostics/metrics*' => Http::sequence()
                ->push([], 500)
                ->push([
                    'status' => 'success',
                    'data' => [
                        'service' => ['name' => 'operations-service', 'status' => 'healthy', 'checked_at' => now()->toIso8601String()],
                        'requests_24h' => ['total' => 9, 'server_errors' => 1, 'status' => 'complete', 'window_start' => now()->subHours(24)->toIso8601String(), 'window_end' => now()->toIso8601String(), 'source' => 'operations-service.api_request_logs'],
                    ],
                ], 200),
        ]);
        $partialRes = $this->getJson('/api/v1/super-admin/platform-modules/pos/diagnostics?fresh=1')->assertOk();
        $partialRes->assertJsonPath('data.partial', true);
        $partialRes->assertJsonPath('data.active_tenants.count', 1);
        $partialRes->assertJsonPath('data.requests_24h.total', 0);
        $partialRes->assertJsonPath('data.requests_24h.server_error_rate_percent', null);
        $partialRes->assertJsonPath('data.services.1.status', 'unknown');

        // 24h boundary & complete metrics with healthy operations-service
        DB::table('api_request_logs')->insert([
            [
                'request_id' => (string) Str::uuid(),
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => 'api/v1/outlets',
                'status_code' => 200,
                'duration_ms' => 12,
                'created_at' => now()->subHours(2),
            ],
            [
                'request_id' => (string) Str::uuid(),
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => 'api/v1/outlets',
                'status_code' => 500,
                'duration_ms' => 15,
                'created_at' => now()->subHours(30), // outside 24h window
            ],
        ]);

        $fullRes = $this->getJson('/api/v1/super-admin/platform-modules/pos/diagnostics?fresh=1')->assertOk();
        $fullRes->assertJsonPath('data.partial', false);
        $fullRes->assertJsonPath('data.requests_24h.total', 10);
        $fullRes->assertJsonPath('data.requests_24h.server_errors', 1);
        $fullRes->assertJsonPath('data.requests_24h.server_error_rate_percent', 10);
        $fullRes->assertJsonPath('data.prerequisites.0.slug', 'core_auth');
        $fullRes->assertJsonPath('data.prerequisites.0.enabled', true);
    }

    public function test_outbox_remains_pending_when_local_cache_succeeds_but_shared_store_fails(): void
    {
        $user = User::factory()->create([
            'role' => 'cashier',
            'is_active' => true,
            'token_version' => 3,
        ]);

        config([
            'cache.stores.revocation.enabled' => true,
            'cache.stores.revocation.driver' => 'array',
        ]);

        $failingShared = new class implements \Illuminate\Contracts\Cache\Repository
        {
            public function get($key, $default = null): mixed
            {
                throw new \RuntimeException('Simulated shared Redis outage');
            }

            public function put($key, $value, $ttl = null): bool
            {
                throw new \RuntimeException('Simulated shared Redis outage');
            }

            public function set($key, $value, $ttl = null): bool
            {
                return false;
            }

            public function delete($key): bool
            {
                return false;
            }

            public function clear(): bool
            {
                return false;
            }

            public function getMultiple($keys, $default = null): iterable
            {
                return [];
            }

            public function setMultiple($values, $ttl = null): bool
            {
                return false;
            }

            public function deleteMultiple($keys): bool
            {
                return false;
            }

            public function has($key): bool
            {
                return false;
            }

            public function pull($key, $default = null): mixed
            {
                return $default;
            }

            public function add($key, $value, $ttl = null): bool
            {
                return false;
            }

            public function increment($key, $value = 1): int|bool
            {
                return false;
            }

            public function decrement($key, $value = 1): int|bool
            {
                return false;
            }

            public function forever($key, $value): bool
            {
                return false;
            }

            public function forget($key): bool
            {
                return false;
            }

            public function remember($key, $ttl, \Closure $callback): mixed
            {
                return $callback();
            }

            public function sear($key, \Closure $callback): mixed
            {
                return $callback();
            }

            public function rememberForever($key, \Closure $callback): mixed
            {
                return $callback();
            }

            public function getStore(): Store
            {
                return new NullStore;
            }
        };

        $localArray = Cache::store('array');
        $currentShared = $failingShared;

        Cache::shouldReceive('store')
            ->andReturnUsing(function (?string $name = null) use (&$currentShared, $localArray) {
                return $name === 'revocation' ? $currentShared : $localArray;
            });

        SharedSecurityStateService::publishUserTokenVersion($user->id, 3);

        $row = DB::table('security_state_outbox')
            ->where('entity_type', 'user')
            ->where('entity_id', (string) $user->id)
            ->first();

        $this->assertNotNull($row);
        $this->assertNull($row->dispatched_at);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->last_error);

        // Restore healthy shared store and reconcile outbox
        $healthyShared = new Repository(new ArrayStore);
        $currentShared = $healthyShared;

        DB::table('security_state_outbox')
            ->where('id', $row->id)
            ->update(['next_retry_at' => now()->subSecond()]);

        $reconcile = SharedSecurityStateService::reconcilePendingOutbox();
        $this->assertSame(1, $reconcile['dispatched']);

        $updated = DB::table('security_state_outbox')->where('id', $row->id)->first();
        $this->assertNotNull($updated->dispatched_at);
        $this->assertNull($updated->last_error);
        $this->assertSame(3, (int) ($healthyShared->get(SharedSecurityStateService::userKey($user->id))['token_version'] ?? 0));
    }
}
