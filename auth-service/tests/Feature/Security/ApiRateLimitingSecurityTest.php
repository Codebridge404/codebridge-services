<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiRateLimitingSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function createTenant(string $slug, string $tier = 'free_personal'): Tenant
    {
        return Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => ucfirst($slug),
            'slug' => $slug.'-'.Str::random(5),
            'status' => 'active',
            'client_tier' => $tier,
        ]);
    }

    private function createUser(Tenant $tenant, string $role = 'organization'): User
    {
        return User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => ucfirst($role).' User',
            'email' => $role.'-'.Str::random(6).'@example.com',
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    public function test_single_user_exceeding_limit_receives_429_and_retry_after(): void
    {
        config([
            'rate_limiting.per_user_per_minute' => 3,
            'rate_limiting.tenant_tiers.free_personal' => 100,
        ]);

        $tenant = $this->createTenant('rl-user');
        $user = $this->createUser($tenant, 'organization');
        Sanctum::actingAs($user);

        for ($i = 0; $i < 3; $i++) {
            $this->getJson('/api/v1/subscriptions')->assertOk();
        }

        $res = $this->getJson('/api/v1/subscriptions')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('code', 'RATE_LIMIT_EXCEEDED')
            ->assertJsonPath('scope', 'user');

        $this->assertGreaterThanOrEqual(1, (int) $res->headers->get('Retry-After'));
    }

    public function test_multiple_users_share_one_tenant_plan_limit_and_tenants_are_isolated(): void
    {
        config([
            'rate_limiting.per_user_per_minute' => 100,
            'rate_limiting.tenant_tiers.free_personal' => 3,
            'rate_limiting.tenant_tiers.business_runner' => 10,
        ]);

        $tenantA = $this->createTenant('rl-tenant-a', 'free_personal');
        $tenantB = $this->createTenant('rl-tenant-b', 'business_runner');

        $userA1 = $this->createUser($tenantA, 'organization');
        $userA2 = $this->createUser($tenantA, 'admin');
        $userB = $this->createUser($tenantB, 'organization');

        // User A1 uses 2 requests, User A2 uses 1 request -> Tenant A hits its 3/min limit
        Sanctum::actingAs($userA1);
        $this->getJson('/api/v1/subscriptions')->assertOk();
        $this->getJson('/api/v1/subscriptions')->assertOk();

        Sanctum::actingAs($userA2);
        $this->getJson('/api/v1/subscriptions')->assertOk();

        // 4th request from User A2 is blocked by Tenant A's shared counter
        $this->getJson('/api/v1/subscriptions')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'RATE_LIMIT_EXCEEDED')
            ->assertJsonPath('scope', 'tenant');

        // Tenant B has its own separate counter and higher plan limit
        Sanctum::actingAs($userB);
        $this->getJson('/api/v1/subscriptions')->assertOk();
    }

    public function test_forged_tenant_header_cannot_escape_tenant_rate_limit(): void
    {
        config([
            'rate_limiting.per_user_per_minute' => 100,
            'rate_limiting.tenant_tiers.free_personal' => 2,
            'rate_limiting.tenant_tiers.enterprise_org' => 1000,
        ]);

        $freeTenant = $this->createTenant('rl-free', 'free_personal');
        $enterpriseTenant = $this->createTenant('rl-ent', 'enterprise_org');
        $freeUser = $this->createUser($freeTenant, 'organization');

        Sanctum::actingAs($freeUser);

        $this->withHeader('X-Tenant-Id', (string) $enterpriseTenant->id)
            ->getJson('/api/v1/subscriptions')
            ->assertOk();
        $this->withHeader('X-Tenant-Id', (string) $enterpriseTenant->id)
            ->getJson('/api/v1/subscriptions')
            ->assertOk();

        // 3rd request still hits freeTenant's 2/min limit despite forged X-Tenant-Id
        $this->withHeader('X-Tenant-Id', (string) $enterpriseTenant->id)
            ->getJson('/api/v1/subscriptions')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('scope', 'tenant');
    }

    public function test_sensitive_login_and_expensive_export_endpoints_enforce_tighter_limits(): void
    {
        config([
            'rate_limiting.per_user_per_minute' => 100,
            'rate_limiting.tenant_tiers.free_personal' => 100,
            'rate_limiting.expensive_per_minute' => 2,
        ]);

        $tenant = $this->createTenant('rl-sensitive');
        $user = $this->createUser($tenant, 'organization');
        Sanctum::actingAs($user);

        // Expensive export endpoint hits 2/min limit
        $this->get('/api/v1/subscriptions/export/csv')->assertOk();
        $this->get('/api/v1/subscriptions/export/csv')->assertOk();
        $this->get('/api/v1/subscriptions/export/csv')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'RATE_LIMIT_EXCEEDED')
            ->assertJsonPath('scope', 'expensive');

        // Login brute-force throttle returns 429 + Retry-After after 5 failed attempts
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'WrongPassword!',
            ]);
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'WrongPassword!',
        ])->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'ACCOUNT_LOCKED_OUT');
    }

    public function test_rate_limiter_fails_open_when_cache_store_is_unavailable(): void
    {
        config([
            'rate_limiting.cache_store' => 'failing_redis',
            'rate_limiting.fail_open_on_cache_error' => true,
        ]);

        $tenant = $this->createTenant('rl-fail-open');
        $user = $this->createUser($tenant, 'organization');
        Sanctum::actingAs($user);

        // Undefined/unavailable cache store triggers exception inside attemptLimit -> fails open cleanly
        $this->getJson('/api/v1/subscriptions')->assertOk();
    }
}
