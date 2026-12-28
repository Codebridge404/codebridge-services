<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Seed Baseline Platform Subscription Plans
 */

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $hasPlanType = Schema::hasColumn('subscription_plans', 'plan_type');
        $hasGraceDays = Schema::hasColumn('subscription_plans', 'grace_period_days');

        $paidModuleIds = Schema::hasTable('platform_modules')
            ? DB::table('platform_modules')
                ->where('is_active', true)
                ->where('is_core', false)
                ->orderBy('sort_order')
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->values()
                ->all()
            : [];

        $defaults = [
            // 2. Individual Module Pricing (plan_type = 'module', 14-day renewal window)
            [
                'name' => 'POS Management',
                'slug' => 'module_pos_management',
                'plan_type' => 'module',
                'grace_period_days' => 14,
                'price' => 5,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'module_ids' => ['pos-management'],
                'features_json' => json_encode([
                    'tier_code' => 'module_pos',
                    'price_annual' => 50,
                    'popular' => false,
                    'modules_included' => ['POS Management'],
                    'module_keys' => ['pos-management'],
                ]),
            ],
            [
                'name' => 'Inventory & Stock Logistics',
                'slug' => 'module_inventory_suite',
                'plan_type' => 'module',
                'grace_period_days' => 14,
                'price' => 5,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'module_ids' => ['inventory-suite'],
                'features_json' => json_encode([
                    'tier_code' => 'module_inventory',
                    'price_annual' => 50,
                    'popular' => false,
                    'modules_included' => ['Inventory & Stock Logistics'],
                    'module_keys' => ['inventory-suite'],
                ]),
            ],
            [
                'name' => 'HRM, Staff & Payroll',
                'slug' => 'module_staff_hrm',
                'plan_type' => 'module',
                'grace_period_days' => 14,
                'price' => 5,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'module_ids' => ['staff-hrm'],
                'features_json' => json_encode([
                    'tier_code' => 'module_hrm',
                    'price_annual' => 50,
                    'popular' => false,
                    'modules_included' => ['HRM, Staff & Payroll'],
                    'module_keys' => ['staff-hrm'],
                ]),
            ],
            [
                'name' => 'Financial Accounting & Invoicing',
                'slug' => 'module_financial_management',
                'plan_type' => 'module',
                'grace_period_days' => 14,
                'price' => 5,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'module_ids' => ['financial-management'],
                'features_json' => json_encode([
                    'tier_code' => 'module_finance',
                    'price_annual' => 50,
                    'popular' => false,
                    'modules_included' => ['Financial Accounting & Invoicing'],
                    'module_keys' => ['financial-management'],
                ]),
            ],
            [
                'name' => 'Customer CRM & Loyalty',
                'slug' => 'module_crm_loyalty',
                'plan_type' => 'module',
                'grace_period_days' => 14,
                'price' => 3,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'module_ids' => ['crm-loyalty'],
                'features_json' => json_encode([
                    'tier_code' => 'module_crm',
                    'price_annual' => 30,
                    'popular' => false,
                    'modules_included' => ['Customer CRM & Loyalty'],
                    'module_keys' => ['crm-loyalty'],
                ]),
            ],
            [
                'name' => 'Bill-Subscription',
                'slug' => 'module_bill_subscription',
                'plan_type' => 'module',
                'grace_period_days' => 14,
                'price' => 3,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'module_ids' => ['bill-subscription'],
                'features_json' => json_encode([
                    'tier_code' => 'module_bill_subscription',
                    'price_annual' => 30,
                    'popular' => false,
                    'modules_included' => ['Bill-Subscription'],
                    'module_keys' => ['bill-subscription'],
                ]),
            ],
            [
                'name' => 'Meeting Management (MMS)',
                'slug' => 'module_meeting_management',
                'plan_type' => 'module',
                'grace_period_days' => 14,
                'price' => 2,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'module_ids' => ['meeting-management'],
                'features_json' => json_encode([
                    'tier_code' => 'module_meetings',
                    'price_annual' => 20,
                    'popular' => false,
                    'modules_included' => ['Meeting Management (MMS)'],
                    'module_keys' => ['meeting-management'],
                ]),
            ],
            [
                'name' => 'Online Storefront',
                'slug' => 'module_shop_storefront',
                'plan_type' => 'module',
                'grace_period_days' => 14,
                'price' => 5,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'module_ids' => ['shop-storefront'],
                'features_json' => json_encode([
                    'tier_code' => 'module_storefront',
                    'price_annual' => 50,
                    'popular' => false,
                    'modules_included' => ['Online Storefront'],
                    'module_keys' => ['shop-storefront'],
                ]),
            ],

            // 3. Family Plan Pricing (plan_type = 'family', unlocks all active business modules)
            [
                'name' => 'Starter Family',
                'slug' => 'family_starter',
                'plan_type' => 'family',
                'grace_period_days' => 14,
                'price' => 19,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 5,
                'module_ids' => [],
                'features_json' => json_encode([
                    'tier_code' => 'family_starter',
                    'price_annual' => 190,
                    'popular' => false,
                    'modules_included' => ['All 8 Business Modules Included'],
                    'module_keys' => $paidModuleIds,
                ]),
            ],
            [
                'name' => 'Business Family',
                'slug' => 'family_business',
                'plan_type' => 'family',
                'grace_period_days' => 14,
                'price' => 39,
                'max_outlets' => 3,
                'max_registers' => 6,
                'max_users' => 20,
                'module_ids' => [],
                'features_json' => json_encode([
                    'tier_code' => 'family_business',
                    'price_annual' => 390,
                    'popular' => true,
                    'modules_included' => ['All 8 Business Modules Included'],
                    'module_keys' => $paidModuleIds,
                ]),
            ],
            [
                'name' => 'Professional Family',
                'slug' => 'family_professional',
                'plan_type' => 'family',
                'grace_period_days' => 14,
                'price' => 79,
                'max_outlets' => 10,
                'max_registers' => 20,
                'max_users' => 50,
                'module_ids' => [],
                'features_json' => json_encode([
                    'tier_code' => 'family_professional',
                    'price_annual' => 790,
                    'popular' => false,
                    'modules_included' => ['All 8 Business Modules Included'],
                    'module_keys' => $paidModuleIds,
                ]),
            ],
        ];

        foreach ($defaults as $d) {
            $planType = $d['plan_type'];
            $graceDays = $d['grace_period_days'];
            $planModuleIds = $d['module_ids'];
            unset($d['plan_type'], $d['grace_period_days'], $d['module_ids']);

            $existing = DB::table('subscription_plans')->where('slug', $d['slug'])->first();

            $payload = array_merge($d, [
                'uuid' => $existing->uuid ?? (string) Str::uuid(),
                'currency' => 'USD',
                'billing_cycle' => 'monthly',
                'is_active' => true,
                'updated_at' => $now,
            ]);

            if (! $existing) {
                $payload['created_at'] = $now;
            }
            if ($hasPlanType) {
                $payload['plan_type'] = $planType;
            }
            if ($hasGraceDays) {
                $payload['grace_period_days'] = $graceDays;
            }

            DB::table('subscription_plans')->updateOrInsert(
                ['slug' => $d['slug']],
                $payload
            );

            // Populate pivot rows for individual module plans (only if the module exists in platform_modules)
            if ($planType === 'module' && ! empty($planModuleIds) && Schema::hasTable('subscription_plan_modules') && Schema::hasTable('platform_modules')) {
                $planId = DB::table('subscription_plans')->where('slug', $d['slug'])->value('id');
                if ($planId) {
                    $existingModIds = DB::table('platform_modules')->whereIn('id', $planModuleIds)->pluck('id')->all();
                    foreach ($existingModIds as $moduleId) {
                        DB::table('subscription_plan_modules')->updateOrInsert(
                            ['plan_id' => $planId, 'module_id' => $moduleId],
                            ['plan_id' => $planId, 'module_id' => $moduleId]
                        );
                    }
                }
            }
        }
    }
}
