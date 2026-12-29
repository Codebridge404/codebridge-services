<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-29
 * Task: Seed internal CodeBridges HQ workspace with Dual-Hat staff memberships & department managers
 */

namespace Database\Seeders;

use App\Models\Auth\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CodeBridgesHqDemoSeeder extends Seeder
{
    /**
     * Seed the internal "CodeBridges HQ" tenant workspace and attach internal staff.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            RoleAndPermissionSeeder::class,
            PlatformOperatorRbacSeeder::class,
            PlatformStaffDemoSeeder::class,
        ]);

        $now = now();
        $roleMap = DB::table('roles')->whereNull('tenant_id')->pluck('id', 'slug')->toArray();
        $superAdmin = DB::table('users')->where('email', 'codebridge2026@gmail.com')->first();

        // 1. Upsert internal "CodeBridges HQ" tenant
        $hqTenant = DB::table('tenants')->where('slug', 'codebridges-hq')->first();
        $enabledModules = ['hrm', 'finance', 'inventory', 'crm', 'meetings', 'pos'];

        if (! $hqTenant) {
            $tenantPayload = [
                'uuid' => (string) Str::uuid(),
                'name' => 'CodeBridges HQ',
                'slug' => 'codebridges-hq',
                'client_tier' => 'enterprise',
                'status' => 'active',
                'owner_user_id' => $superAdmin?->id,
                'currency' => 'USD',
                'default_language' => 'en',
                'enabled_modules' => json_encode($enabledModules),
                'max_outlets' => 999,
                'max_registers' => 999,
                'max_users' => 999,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $hqTenantId = (int) DB::table('tenants')->insertGetId($tenantPayload);
        } else {
            $hqTenantId = (int) $hqTenant->id;
            DB::table('tenants')->where('id', $hqTenantId)->update([
                'client_tier' => 'enterprise',
                'status' => 'active',
                'owner_user_id' => $superAdmin?->id,
                'enabled_modules' => json_encode($enabledModules),
                'max_outlets' => 999,
                'max_registers' => 999,
                'max_users' => 999,
                'updated_at' => $now,
            ]);
        }

        // Attach Platform Super Admin as Organization Owner of CodeBridges HQ (Dual-Hat Root + Company Owner)
        if ($superAdmin) {
            $this->attachToHq((int) $superAdmin->id, $hqTenantId, $roleMap['organization'] ?? null, $now);
        }

        // Sync tenant_modules rows if table exists
        if (Schema::hasTable('tenant_modules')) {
            $availableModuleIds = DB::table('platform_modules')->pluck('id')->all();
            foreach ($enabledModules as $modId) {
                if (! in_array($modId, $availableModuleIds, true)) {
                    continue;
                }
                DB::table('tenant_modules')->updateOrInsert(
                    ['tenant_id' => $hqTenantId, 'module_id' => $modId],
                    [
                        'is_active' => true,
                        'activated_by' => $superAdmin?->id,
                        'updated_at' => $now,
                        'created_at' => $now,
                    ]
                );
            }
        }

        // 2. Seed dedicated internal department managers (Tenant-only, zero /super-admin/* access)
        $passwordHash = Hash::make('Code@2026');
        $deptManagers = [
            [
                'email' => 'hr@codebridges.test',
                'name' => 'Hanna HR Manager',
                'role' => 'hr_manager',
            ],
            [
                'email' => 'sales@codebridges.test',
                'name' => 'Sovann CRM Manager',
                'role' => 'crm_manager',
            ],
        ];

        foreach ($deptManagers as $mgr) {
            $user = User::updateOrCreate(
                ['email' => $mgr['email']],
                [
                    'name' => $mgr['name'],
                    'password' => $passwordHash,
                    'email_verified_at' => $now,
                    'is_active' => true,
                ]
            );

            $this->attachToHq($user->id, $hqTenantId, $roleMap[$mgr['role']] ?? null, $now);
        }

        // 3. Attach the 5 Dual-Hat Platform Operators to CodeBridges HQ as 'employee' (for ESS / Meetings)
        $platformStaffEmails = [
            'support@codebridges.test',
            'billing@codebridges.test',
            'ops@codebridges.test',
            'devops@codebridges.test',
            'auditor@codebridges.test',
        ];

        $employeeRoleId = $roleMap['employee'] ?? null;
        $platformStaffUsers = DB::table('users')->whereIn('email', $platformStaffEmails)->get(['id']);

        foreach ($platformStaffUsers as $staffUser) {
            $this->attachToHq((int) $staffUser->id, $hqTenantId, $employeeRoleId, $now);
        }
    }

    private function attachToHq(int $userId, int $tenantId, ?int $roleId, $now): void
    {
        DB::table('tenant_users')->updateOrInsert(
            ['tenant_id' => $tenantId, 'user_id' => $userId],
            [
                'status' => 'active',
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        if ($roleId) {
            DB::table('user_roles')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $userId, 'role_id' => $roleId],
                [
                    'is_active' => true,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );
        }
    }
}
