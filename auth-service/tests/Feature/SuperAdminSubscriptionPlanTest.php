<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Super Admin Subscription Plans & Tiers CRUD Tests
 */

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use Database\Seeders\ClientTierSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminSubscriptionPlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_type_and_grace_days_are_validated_saved_and_visible_in_both_catalogs(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'tenant_id' => null]));
        $url = '/api/v1/super-admin/subscription-plans';
        $payload = [
            'name' => 'Family', 'tier_code' => 'business_runner', 'priceMonthly' => 49,
            'maxOutlets' => 1, 'maxRegisters' => 1, 'maxStaff' => 5,
        ];
        $this->postJson($url, $payload + ['plan_type' => 'invalid', 'grace_period_days' => 91])
            ->assertUnprocessable()->assertJsonValidationErrors(['plan_type', 'grace_period_days']);
        $id = $this->postJson($url, $payload + ['plan_type' => 'family', 'grace_period_days' => 21])
            ->assertCreated()->json('data.id');
        $this->patchJson("{$url}/{$id}", ['priceMonthly' => 50])->assertOk();
        foreach ([$url, '/api/v1/tenants/subscription-plans'] as $catalog) {
            $this->getJson($catalog)->assertOk()->assertJsonPath('data.0.plan_type', 'family')
                ->assertJsonPath('data.0.grace_period_days', 21);
        }
        $this->putJson("{$url}/{$id}", ['plan_type' => 'unknown', 'grace_period_days' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['plan_type', 'grace_period_days']);
        $this->patchJson("{$url}/{$id}", ['plan_type' => 'module', 'grace_period_days' => 1])->assertOk();
        $this->assertDatabaseHas('subscription_plans', ['id' => $id, 'plan_type' => 'module', 'grace_period_days' => 1]);
        $this->patchJson("{$url}/{$id}", ['plan_type' => null, 'grace_period_days' => null])->assertOk();
        $this->assertDatabaseHas('subscription_plans', ['id' => $id, 'plan_type' => null, 'grace_period_days' => 14]);
    }

    public function test_super_admin_can_list_create_update_and_delete_subscription_plans(): void
    {
        $superAdmin = User::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Platform Super Admin',
            'email' => 'superadmin-plans@example.com',
            'password' => bcrypt('password'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        Sanctum::actingAs($superAdmin);
        $this->seed(ClientTierSeeder::class);
        $this->seed(SubscriptionPlanSeeder::class);

        DB::table('platform_modules')->insert([
            [
                'id' => 'pos',
                'name' => 'Point of Sale',
                'category' => 'Commerce',
                'description' => 'POS Terminal',
                'icon' => 'ShoppingCart',
                'href' => '/pos/dashboard',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'id' => 'inventory',
                'name' => 'Inventory',
                'category' => 'Operations',
                'description' => 'Inventory Management',
                'icon' => 'Boxes',
                'href' => '/inventory/dashboard',
                'is_core' => false,
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'id' => 'bill-subscription',
                'name' => 'Subscription Tracker',
                'category' => 'Finance',
                'description' => 'Core Billing Utility',
                'icon' => 'Zap',
                'href' => '/subscription',
                'is_core' => true,
                'is_active' => true,
                'sort_order' => 3,
            ],
        ]);

        // Dynamic Client Tiers CRUD
        $tierRes = $this->postJson('/api/v1/super-admin/client-tiers', [
            'name' => 'VIP Franchise',
            'code' => 'vip_franchise',
            'default_max_outlets' => 100,
            'default_max_registers' => 300,
            'default_max_users' => 1000,
        ])->assertCreated();

        $tierId = $tierRes->json('data.id');
        $this->putJson("/api/v1/super-admin/client-tiers/{$tierId}", ['name' => 'VIP Global'])->assertOk();

        $this->getJson('/api/v1/super-admin/subscription-plans')
            ->assertOk()
            ->assertJsonPath('summary.total_plans', 11)
            ->assertJsonCount(3, 'available_modules');

        // Create new plan mapped to the dynamically created tier + custom currency + bundled modules
        $createRes = $this->postJson('/api/v1/super-admin/subscription-plans', [
            'name' => 'Custom Franchise',
            'tier_code' => 'vip_franchise',
            'currency' => 'KHR',
            'priceMonthly' => 299,
            'priceAnnual' => 2990,
            'maxOutlets' => 25,
            'maxRegisters' => 100,
            'maxStaff' => 250,
            'modulesIncluded' => ['POS System', 'Inventory'],
            'module_keys' => ['pos', 'inventory'],
            'popular' => true,
        ])->assertCreated();

        $planId = $createRes->json('data.id');

        // Assign plan to a tenant and verify enabled_modules + tenant_modules sync (including core module)
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Acme Retail',
            'slug' => 'acme-retail',
            'client_tier' => 'free_personal',
            'status' => 'active',
        ]);

        $this->putJson("/api/v1/super-admin/tenants/{$tenant->id}/subscription", [
            'plan_name' => 'Custom Franchise',
            'billing_cycle' => 'quarterly',
            'price' => 299,
            'currency' => 'KHR',
            'client_tier' => 'vip_franchise',
        ])->assertOk();

        $syncedModules = json_decode((string) DB::table('tenants')->where('id', $tenant->id)->value('enabled_modules'), true);
        $this->assertEqualsCanonicalizing(['pos', 'inventory', 'bill-subscription'], $syncedModules);
        $this->assertTrue((bool) DB::table('tenant_modules')->where('tenant_id', $tenant->id)->where('module_id', 'pos')->value('is_active'));

        // Update plan
        $this->putJson("/api/v1/super-admin/subscription-plans/{$planId}", [
            'priceMonthly' => 349,
            'is_active' => false,
        ])->assertOk();

        // Delete plan & custom tier
        $this->deleteJson("/api/v1/super-admin/subscription-plans/{$planId}")->assertOk();
        $this->deleteJson("/api/v1/super-admin/client-tiers/{$tierId}")->assertOk();
    }
}
