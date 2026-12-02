<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Seed Baseline Platform Subscription Plans
 */

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $defaults = [
            [
                'name' => 'A-La-Carte Single Module',
                'slug' => 'modular',
                'price' => 19,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'features_json' => json_encode([
                    'tier_code' => 'modular_single',
                    'price_annual' => 190,
                    'popular' => false,
                    'modules_included' => ['Select Any 1 Independent Module (POS, Inventory, HRM, CRM, or Finance)'],
                ]),
            ],
            [
                'name' => 'Starter Business',
                'slug' => 'starter',
                'price' => 29,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 5,
                'features_json' => json_encode([
                    'tier_code' => 'free_personal',
                    'price_annual' => 290,
                    'popular' => false,
                    'modules_included' => ['POS System', 'Basic Inventory'],
                ]),
            ],
            [
                'name' => 'Growth & Multi-Outlet',
                'slug' => 'growth',
                'price' => 79,
                'max_outlets' => 5,
                'max_registers' => 15,
                'max_users' => 25,
                'features_json' => json_encode([
                    'tier_code' => 'business_runner',
                    'price_annual' => 790,
                    'popular' => true,
                    'modules_included' => ['POS System', 'Advanced Inventory', 'Staff & HRM', 'Kitchen KDS', 'Customer CFD'],
                ]),
            ],
            [
                'name' => 'Enterprise Scale',
                'slug' => 'enterprise',
                'price' => 199,
                'max_outlets' => 50,
                'max_registers' => 200,
                'max_users' => 100,
                'features_json' => json_encode([
                    'tier_code' => 'enterprise_org',
                    'price_annual' => 1990,
                    'popular' => false,
                    'modules_included' => ['POS System', 'All 8 Ecosystem Services', 'Custom Domain', 'Dedicated Database', '24/7 SLA Support'],
                ]),
            ],
        ];

        foreach ($defaults as $d) {
            DB::table('subscription_plans')->updateOrInsert(
                ['slug' => $d['slug']],
                array_merge($d, [
                    'uuid' => (string) Str::uuid(),
                    'currency' => 'USD',
                    'billing_cycle' => 'monthly',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
            );
        }
    }
}
