<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace Database\Seeders;

use App\Models\Auth\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 0. Seed Granular Permissions, System Roles, Role-Permission Mappings, Platform Modules, Plans, Payment Providers, and API Clients
        $this->call([
            PermissionSeeder::class,
            RoleSeeder::class,
            RolePermissionSeeder::class,
            PlatformOperatorRbacSeeder::class,
            SmokeTestSeeder::class,
            PlatformModuleSeeder::class,
            ClientTierSeeder::class,
            SubscriptionPlanSeeder::class,
            PaymentProviderAccountSeeder::class,
            ApiClientSeeder::class,
            NotificationProviderSeeder::class,
        ]);

        // 1. Seed Platform Super Admin account
        $roleMap = DB::table('roles')->pluck('id', 'slug')->toArray();

        $users = [
            [
                'email' => 'codebridge2026@gmail.com',
                'name' => 'CodeBridges',
                'role' => 'super_admin',
                'role_id' => $roleMap['super_admin'] ?? null,
                'password' => Hash::make('Code@2026'),
                'pin_code' => null,
            ],
        ];

        foreach ($users as $userData) {
            User::updateOrCreate(
                ['email' => $userData['email']],
                [
                    'name' => $userData['name'],
                    'role' => $userData['role'],
                    'role_id' => $userData['role_id'],
                    'outlet_id' => null,
                    'pin_code' => $userData['pin_code'],
                    'password' => $userData['password'],
                ]
            );
        }

        // 2. Seed Workspaces, Memberships, Subscriptions, Outlets & POS Cashier PINs
        $this->call([
            TenantSeeder::class,
            MeetingSeeder::class,
        ]);
    }
}
