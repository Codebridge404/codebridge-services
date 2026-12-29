<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-28
 * Task: Seed test Platform Operator staff accounts for RBAC verification
 */

namespace Database\Seeders;

use App\Models\Auth\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class PlatformStaffDemoSeeder extends Seeder
{
    /**
     * Seed one test account for each built-in internal platform operator role.
     */
    public function run(): void
    {
        // Ensure platform operator roles and permissions exist first.
        $this->call(PlatformOperatorRbacSeeder::class);

        $roleMap = DB::table('roles')
            ->whereNull('tenant_id')
            ->pluck('id', 'slug')
            ->toArray();

        $hasEmailVerifiedAt = Schema::hasColumn('users', 'email_verified_at');
        $hasIsActive = Schema::hasColumn('users', 'is_active');
        $hasStatus = Schema::hasColumn('users', 'status');

        $staffAccounts = [
            [
                'email' => 'support@codebridges.test',
                'name' => 'Sophea Support',
                'role' => 'platform_support',
            ],
            [
                'email' => 'billing@codebridges.test',
                'name' => 'Bora Billing',
                'role' => 'platform_billing',
            ],
            [
                'email' => 'ops@codebridges.test',
                'name' => 'Oudom Operations',
                'role' => 'platform_ops',
            ],
            [
                'email' => 'devops@codebridges.test',
                'name' => 'Dara DevOps',
                'role' => 'platform_devops',
            ],
            [
                'email' => 'auditor@codebridges.test',
                'name' => 'Akan Auditor',
                'role' => 'platform_auditor',
            ],
        ];

        $now = now();
        $passwordHash = Hash::make('Code@2026');

        foreach ($staffAccounts as $staff) {
            $attributes = [
                'name' => $staff['name'],
                'role' => $staff['role'],
                'role_id' => $roleMap[$staff['role']] ?? null,
                'tenant_id' => null,
                'outlet_id' => null,
                'pin_code' => null,
                'password' => $passwordHash,
            ];

            if ($hasEmailVerifiedAt) {
                $attributes['email_verified_at'] = $now;
            }
            if ($hasIsActive) {
                $attributes['is_active'] = true;
            }
            if ($hasStatus) {
                $attributes['status'] = 'active';
            }

            User::updateOrCreate(
                ['email' => $staff['email']],
                $attributes
            );
        }
    }
}
