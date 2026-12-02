<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-02
 * Task: Seed Baseline Dynamic Client Tiers
 */

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClientTierSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $tiers = [
            [
                'code' => 'free_personal',
                'name' => 'Starter',
                'description' => 'Entry-level single-outlet tier with Free Forever SaaS tracking cap.',
                'default_max_outlets' => 1,
                'default_max_registers' => 2,
                'default_max_users' => 5,
                'sort_order' => 1,
            ],
            [
                'code' => 'modular_single',
                'name' => 'A-La-Carte',
                'description' => 'Single independent module tier for focused operations.',
                'default_max_outlets' => 1,
                'default_max_registers' => 2,
                'default_max_users' => 10,
                'sort_order' => 2,
            ],
            [
                'code' => 'business_runner',
                'name' => 'Growth',
                'description' => 'Multi-outlet business runner tier for growing retail and F&B teams.',
                'default_max_outlets' => 5,
                'default_max_registers' => 15,
                'default_max_users' => 25,
                'sort_order' => 3,
            ],
            [
                'code' => 'enterprise_org',
                'name' => 'Enterprise',
                'description' => 'Full multi-branch enterprise suite with custom domain and SLA.',
                'default_max_outlets' => 50,
                'default_max_registers' => 200,
                'default_max_users' => 500,
                'sort_order' => 4,
            ],
        ];

        foreach ($tiers as $t) {
            DB::table('client_tiers')->updateOrInsert(
                ['code' => $t['code']],
                array_merge($t, [
                    'uuid' => (string) Str::uuid(),
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
            );
        }
    }
}
