<?php

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Models\Organization\Outlet;
use App\Models\Organization\Tenant;
use App\Services\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminPhase2Test extends TestCase
{
    use RefreshDatabase;

    private function createPlatformSuperAdmin(): User
    {
        return User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => null,
            'name' => 'Platform Super Admin',
            'email' => 'sa-phase2-'.Str::random(5).'@codebridge.test',
            'password' => bcrypt('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);
    }

    private function issueReauthGrant(User $actor): string
    {
        return app(PasskeyService::class)->createReauthGrant($actor, 'user_default:'.$actor->id, 'platform_admin');
    }

    public function test_public_status_and_authorization_guards(): void
    {
        // BE #45: Public status endpoint works without auth and exposes no tenant PII
        $this->getJson('/api/v1/public/status')
            ->assertOk()
            ->assertJsonStructure(['success', 'data' => ['overall_status', 'services', 'incidents', 'updated_at']]);

        // Unauthenticated / non-platform-super-admin blocked on SuperAdmin endpoints
        $this->getJson('/api/v1/super-admin/infrastructure/redis-health')->assertStatus(401);
        $this->postJson('/api/v1/super-admin/quotas/check-overages')->assertStatus(401);

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Normal Org',
            'slug' => 'normal-org-'.Str::random(5),
            'status' => 'active',
        ]);
        $tenantAdmin = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Tenant Admin',
            'email' => 'tadmin-'.Str::random(5).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        Sanctum::actingAs($tenantAdmin);
        $this->getJson('/api/v1/super-admin/infrastructure/redis-health')->assertStatus(403);
        $this->postJson('/api/v1/super-admin/quotas/check-overages')->assertStatus(403);
        $this->postJson('/api/v1/super-admin/tenants/provision-wizard')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/retention-policies')->assertStatus(403);
    }

    public function test_revenue_by_currency_redis_health_and_quota_overages(): void
    {
        $sa = $this->createPlatformSuperAdmin();

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Busy Cafe',
            'slug' => 'busy-cafe-'.Str::random(5),
            'status' => 'active',
            'max_outlets' => 1,
            'max_users' => 5,
        ]);
        Outlet::create(['tenant_id' => $tenant->id, 'name' => 'Main', 'code' => 'M-1', 'is_active' => true]);

        Sanctum::actingAs($sa);

        // BE #43: Revenue analytics exposes USD/KHR by_currency and dynamic reauth_telemetry
        $revRes = $this->getJson('/api/v1/super-admin/analytics/revenue')
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'data' => [
                    'by_currency' => ['USD', 'KHR'],
                    'reauth_telemetry' => ['protected_actions_count', 'reauth_grants_24h', 'reauth_denials_24h'],
                ],
            ]);
        $this->assertGreaterThanOrEqual(15, (int) $revRes->json('data.reauth_telemetry.protected_actions_count'));

        // BE #44: Redis & Horizon health endpoint
        $this->getJson('/api/v1/super-admin/infrastructure/redis-health')
            ->assertOk()
            ->assertJsonStructure(['success', 'data' => ['overall_status', 'auth_redis', 'operations_service', 'horizon']]);

        // BE #46: Quota overage engine detects 100% outlet usage (1/1)
        $this->postJson('/api/v1/super-admin/quotas/check-overages')
            ->assertOk()
            ->assertJsonPath('data.alerts_triggered', 1)
            ->assertJsonPath('data.alerts.0.resource', 'outlets')
            ->assertJsonPath('data.alerts.0.threshold_pct', 100);
    }

    public function test_provision_wizard_and_retention_policies_require_reauth(): void
    {
        $sa = $this->createPlatformSuperAdmin();
        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Enterprise',
            'slug' => 'enterprise-'.Str::random(4),
            'price' => 79.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'features_json' => json_encode(['tier_code' => 'enterprise_org', 'module_keys' => ['pos', 'inventory']]),
            'max_outlets' => 10,
            'max_registers' => 20,
            'max_users' => 50,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($sa);

        // Missing grant token rejected with 403 REAUTHENTICATION_REQUIRED
        $this->postJson('/api/v1/super-admin/tenants/provision-wizard', [
            'tenant_name' => 'Wizard Bakery',
            'owner_name' => 'Owner',
            'owner_email' => 'owner@wizard.test',
            'owner_password' => 'Password123!',
            'outlet_name' => 'HQ Branch',
        ])->assertStatus(403)->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');

        // BE #47: Atomic tenant provisioning with grant token
        $grant1 = $this->issueReauthGrant($sa);
        $this->withHeaders(['X-Grant-Token' => $grant1])
            ->postJson('/api/v1/super-admin/tenants/provision-wizard', [
                'tenant_name' => 'Wizard Bakery',
                'owner_name' => 'Owner',
                'owner_email' => 'owner@wizard.test',
                'owner_password' => 'Password123!',
                'outlet_name' => 'HQ Branch',
                'plan_id' => $planId,
                'custom_domain' => 'pos.wizardbakery.test',
            ])->assertStatus(201)
            ->assertJsonPath('data.client_tier', 'enterprise_org');

        $this->assertDatabaseHas('tenants', ['name' => 'Wizard Bakery', 'client_tier' => 'enterprise_org']);
        $this->assertDatabaseHas('tenant_domains', ['domain' => 'pos.wizardbakery.test', 'ssl_status' => 'pending']);
        $this->assertDatabaseHas('tenant_subscriptions', ['max_outlets' => 10, 'max_registers' => 20, 'max_users' => 50]);

        // Invalid and duplicate custom_domain rejected with 422 (not 500)
        $grantInvalid = $this->issueReauthGrant($sa);
        $this->withHeaders(['X-Grant-Token' => $grantInvalid])
            ->postJson('/api/v1/super-admin/tenants/provision-wizard', [
                'tenant_name' => 'Invalid Domain Bakery',
                'owner_name' => 'Owner 2',
                'owner_email' => 'owner2@wizard.test',
                'owner_password' => 'Password123!',
                'outlet_name' => 'HQ',
                'custom_domain' => 'http://bad-domain/path',
            ])->assertStatus(422)->assertJsonValidationErrors(['custom_domain']);

        $grantDup = $this->issueReauthGrant($sa);
        $this->withHeaders(['X-Grant-Token' => $grantDup])
            ->postJson('/api/v1/super-admin/tenants/provision-wizard', [
                'tenant_name' => 'Dup Domain Bakery',
                'owner_name' => 'Owner 3',
                'owner_email' => 'owner3@wizard.test',
                'owner_password' => 'Password123!',
                'outlet_name' => 'HQ',
                'custom_domain' => 'pos.wizardbakery.test',
            ])->assertStatus(422)->assertJsonValidationErrors(['custom_domain']);

        // BE #48: Retention policies GET + dry-run + PUT with reauth
        $this->getJson('/api/v1/super-admin/retention-policies')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->putJson('/api/v1/super-admin/retention-policies', [
            'policies' => [['domain' => 'api_request_logs', 'retention_days' => 60]],
        ])->assertStatus(403)->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');

        $grant2 = $this->issueReauthGrant($sa);
        $this->withHeaders(['X-Grant-Token' => $grant2])
            ->putJson('/api/v1/super-admin/retention-policies', [
                'policies' => [
                    ['domain' => 'api_request_logs', 'retention_days' => 60, 'archive_before_delete' => true, 'is_enabled' => true],
                ],
                'dry_run' => false,
            ])->assertOk()
            ->assertJsonPath('eligible_for_pruning.api_request_logs', 0);

        $this->assertDatabaseHas('platform_retention_policies', ['domain' => 'api_request_logs', 'retention_days' => 60]);
    }
}
