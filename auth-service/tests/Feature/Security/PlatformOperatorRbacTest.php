<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-28
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use App\Services\UserAuthorizationService;
use Database\Seeders\PlatformOperatorRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformOperatorRbacTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformOperatorRbacSeeder::class);
    }

    private function createPlatformOperator(string $roleSlug): User
    {
        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => null,
            'name' => 'Operator '.$roleSlug,
            'email' => $roleSlug.'-'.Str::random(6).'@codebridges.io',
            'password' => bcrypt('Password123!'),
            'role' => $roleSlug,
            'is_active' => true,
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->whereNull('tenant_id')->value('id');
        if (! $roleId && $roleSlug === 'super_admin') {
            $roleId = DB::table('roles')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => null,
                'company_id' => null,
                'parent_role' => 'super_admin',
                'scope' => 'platform',
                'name' => 'Super Administrator',
                'slug' => 'super_admin',
                'is_system' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($roleId) {
            DB::table('user_roles')->insert([
                'user_id' => $user->id,
                'role_id' => $roleId,
                'tenant_id' => null,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $user;
    }

    public function test_seeder_creates_platform_roles_and_permissions_with_platform_scope(): void
    {
        $platformRoles = DB::table('roles')
            ->where('scope', 'platform')
            ->whereNull('tenant_id')
            ->pluck('slug')
            ->all();

        foreach (['platform_billing', 'platform_support', 'platform_ops', 'platform_devops', 'platform_auditor'] as $slug) {
            $this->assertContains($slug, $platformRoles);
        }

        $permissionCount = DB::table('permissions')->where('scope', 'platform')->count();
        $this->assertGreaterThanOrEqual(25, $permissionCount);
    }

    public function test_platform_billing_operator_can_manage_billing_but_is_blocked_from_provider_secrets_and_infra(): void
    {
        $billingUser = $this->createPlatformOperator('platform_billing');

        $this->assertTrue(UserAuthorizationService::isPlatformOperator($billingUser));
        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($billingUser, 'platform.billing.manage'));
        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($billingUser, 'platform.promos.manage'));
        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($billingUser, 'platform.radar.manage'));
        $this->assertFalse(UserAuthorizationService::hasPlatformPermission($billingUser, 'platform.infra.manage'));
        $this->assertFalse(UserAuthorizationService::hasPlatformPermission($billingUser, 'platform.impersonate.request'));

        Sanctum::actingAs($billingUser);

        // Allowed billing endpoints
        $this->getJson('/api/v1/super-admin/subscription-plans')->assertOk();
        $this->getJson('/api/v1/super-admin/promo-codes')->assertOk();
        $this->getJson('/api/v1/super-admin/subscriptions/expiring')->assertOk();
        $this->getJson('/api/v1/super-admin/billing/providers')->assertOk();

        // Strictly super_admin-only provider secret creation must remain blocked
        $this->postJson('/api/v1/super-admin/billing/providers', [
            'name' => 'Unauthorized Gateway',
            'provider' => 'stripe',
            'merchant_id' => 'm_123',
            'environment' => 'sandbox',
            'api_base_url' => 'https://api.stripe.com',
            'api_key' => 'sk_test_1234567890',
        ])->assertStatus(403);
    }

    public function test_platform_support_and_auditor_enforce_least_privilege_boundaries(): void
    {
        $supportUser = $this->createPlatformOperator('platform_support');
        $auditorUser = $this->createPlatformOperator('platform_auditor');

        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($supportUser, 'platform.support.manage'));
        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($supportUser, 'platform.tenants.view'));
        $this->assertFalse(UserAuthorizationService::hasPlatformPermission($supportUser, 'platform.promos.manage'));
        $this->assertFalse(UserAuthorizationService::hasPlatformPermission($supportUser, 'platform.billing.manage'));

        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($auditorUser, 'platform.audit.view'));
        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($auditorUser, 'platform.analytics.view'));
        $this->assertFalse(UserAuthorizationService::hasPlatformPermission($auditorUser, 'platform.billing.manage'));
        $this->assertFalse(UserAuthorizationService::hasPlatformPermission($auditorUser, 'platform.tenants.manage'));

        Sanctum::actingAs($supportUser);
        $this->getJson('/api/v1/super-admin/promo-codes')->assertStatus(403);

        Sanctum::actingAs($auditorUser);
        $this->getJson('/api/v1/super-admin/promo-codes')->assertStatus(403);
    }

    public function test_tenant_users_are_strictly_blocked_from_platform_control_plane(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Customer Org',
            'slug' => 'customer-org-'.Str::random(5),
            'status' => 'active',
            'client_tier' => 'business_runner',
        ]);

        $orgOwner = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Org Owner',
            'email' => 'owner-'.Str::random(6).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'organization',
            'is_active' => true,
        ]);

        $this->assertFalse(UserAuthorizationService::isPlatformOperator($orgOwner));
        $this->assertFalse(UserAuthorizationService::hasPlatformPermission($orgOwner, 'platform.billing.manage'));

        Sanctum::actingAs($orgOwner);
        $this->getJson('/api/v1/super-admin/promo-codes')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/subscriptions/expiring')->assertStatus(403);
    }

    public function test_super_admin_retains_wildcard_access_across_all_platform_permissions(): void
    {
        $root = $this->createPlatformOperator('super_admin');

        $this->assertTrue(UserAuthorizationService::hasPlatformSuperAdminRole($root));
        $this->assertTrue(UserAuthorizationService::isPlatformOperator($root));
        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($root, 'platform.billing.manage'));
        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($root, 'platform.infra.manage'));
        $this->assertTrue(UserAuthorizationService::hasPlatformPermission($root, 'platform.audit.view'));

        Sanctum::actingAs($root);
        $this->getJson('/api/v1/super-admin/promo-codes')->assertOk();
        $this->getJson('/api/v1/super-admin/subscriptions/expiring')->assertOk();
    }
}
