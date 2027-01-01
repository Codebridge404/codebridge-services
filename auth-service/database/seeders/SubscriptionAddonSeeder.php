<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SubscriptionAddonSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('subscription_addons')) {
            return;
        }

        $now = now();
        $defaults = [
            [
                'code' => 'addon_outlet',
                'name' => 'Extra Store Outlet',
                'resource_type' => 'outlet',
                'units_per_quantity' => 1,
                'monthly_price' => 5.00,
                'annual_price' => 50.00,
                'currency' => 'USD',
                'is_active' => true,
            ],
            [
                'code' => 'addon_staff',
                'name' => 'Extra Staff Member',
                'resource_type' => 'staff',
                'units_per_quantity' => 1,
                'monthly_price' => 1.00,
                'annual_price' => 10.00,
                'currency' => 'USD',
                'is_active' => true,
            ],
            [
                'code' => 'addon_register',
                'name' => 'Extra POS Register',
                'resource_type' => 'register',
                'units_per_quantity' => 1,
                'monthly_price' => 3.00,
                'annual_price' => 30.00,
                'currency' => 'USD',
                'is_active' => true,
            ],
        ];

        foreach ($defaults as $row) {
            $exists = DB::table('subscription_addons')->where('code', $row['code'])->first();
            if (! $exists) {
                DB::table('subscription_addons')->insert(array_merge($row, [
                    'uuid' => (string) Str::uuid(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            }
        }
    }
}
