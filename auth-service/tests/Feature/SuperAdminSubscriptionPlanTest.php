<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Super Admin Subscription Plans & Tiers CRUD Tests
 */

namespace Tests\Feature;

use App\Models\Auth\User;
use Database\Seeders\ClientTierSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminSubscriptionPlanTest extends TestCase
{
    use RefreshDatabase;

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
            ->assertJsonPath('summary.total_plans', 4);

        // Create new plan mapped to the dynamically created tier + custom currency
        $createRes = $this->postJson('/api/v1/super-admin/subscription-plans', [
            'name' => 'Custom Franchise',
            'tier_code' => 'vip_franchise',
            'currency' => 'KHR',
            'priceMonthly' => 299,
            'priceAnnual' => 2990,
            'maxOutlets' => 25,
            'maxRegisters' => 100,
            'maxStaff' => 250,
            'modulesIncluded' => ['POS System', 'Inventory', 'HRM'],
            'popular' => true,
        ])->assertCreated();

        $planId = $createRes->json('data.id');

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
