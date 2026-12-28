<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PlatformOperatorRbacSeeder extends Seeder
{
    /**
     * Granular platform-scoped permission keys and descriptions.
     *
     * @var array<string, string>
     */
    public const PLATFORM_PERMISSIONS = [
        'platform.dashboard.view' => 'View platform control plane overview dashboard and global search',
        'platform.analytics.view' => 'View cross-tenant SaaS revenue and tenant health analytics',
        'platform.tenants.view' => 'View tenant workspaces, domains, and subscription profiles',
        'platform.tenants.manage' => 'Create, update, suspend, and manage tenant workspaces',
        'platform.users.view' => 'View platform and tenant user directories',
        'platform.users.manage' => 'Create, update, and manage user accounts across the platform',
        'platform.modules.manage' => 'Manage platform module catalog and diagnostics',
        'platform.quotas.manage' => 'Monitor and manage tenant subscription quota overages',
        'platform.billing.manage' => 'Manage platform subscription plans, client tiers, billing providers, and payment overrides',
        'platform.promos.manage' => 'Create, update, and manage SaaS promotional discount codes',
        'platform.radar.manage' => 'View subscription renewal radar and extend tenant grace periods',
        'platform.reconciliation.manage' => 'Perform platform payment settlement reconciliation',
        'platform.reports.view' => 'View platform financial, billing, and compliance reports',
        'platform.support.manage' => 'Manage platform support desk tickets and tenant assistance workflows',
        'platform.communications.manage' => 'Create and manage broadcast announcements and platform communications',
        'platform.orders.view' => 'View platform subscription orders and invoices',
        'platform.impersonate.request' => 'Request supervised tenant impersonation sessions for support',
        'platform.infra.manage' => 'Manage platform infrastructure, queues, storage, and feature flags',
        'platform.api_keys.manage' => 'Manage platform-level API keys and integration credentials',
        'platform.telemetry.view' => 'Inspect infrastructure telemetry, slow queries, error logs, and Redis health',
        'platform.deliveries.replay' => 'Inspect and replay webhook and notification delivery logs',
        'platform.smoke_tests.manage' => 'Manage and execute platform smoke test suites and runs',
        'platform.audit.view' => 'Inspect immutable platform audit trail logs',
        'platform.security.view' => 'Inspect security events, IP allowlists, and threat telemetry',
        'platform.sessions.view' => 'Inspect active platform and user device sessions',
        'platform.roles.view' => 'View platform and tenant role definitions and permission matrices',
        'platform.settings.manage' => 'Manage platform configuration and data retention policies',
    ];

    /**
     * Built-in platform operator roles mapped to their default permission keys.
     *
     * @var array<string, list<string>>
     */
    public const DEFAULT_ROLE_PERMISSIONS = [
        'platform_billing' => [
            'platform.dashboard.view',
            'platform.billing.manage',
            'platform.promos.manage',
            'platform.radar.manage',
            'platform.reconciliation.manage',
            'platform.reports.view',
        ],
        'platform_support' => [
            'platform.dashboard.view',
            'platform.support.manage',
            'platform.communications.manage',
            'platform.orders.view',
            'platform.tenants.view',
            'platform.users.view',
            'platform.impersonate.request',
        ],
        'platform_ops' => [
            'platform.dashboard.view',
            'platform.tenants.manage',
            'platform.tenants.view',
            'platform.quotas.manage',
            'platform.modules.manage',
            'platform.users.view',
        ],
        'platform_devops' => [
            'platform.dashboard.view',
            'platform.infra.manage',
            'platform.api_keys.manage',
            'platform.telemetry.view',
            'platform.deliveries.replay',
            'platform.smoke_tests.manage',
        ],
        'platform_auditor' => [
            'platform.dashboard.view',
            'platform.analytics.view',
            'platform.audit.view',
            'platform.security.view',
            'platform.sessions.view',
            'platform.roles.view',
            'platform.reports.view',
        ],
    ];

    /**
     * Metadata for the 5 built-in internal platform operator roles.
     *
     * @var array<string, array{name: string, description: string}>
     */
    public const PLATFORM_ROLES = [
        'platform_billing' => [
            'name' => 'Platform Billing Operator',
            'description' => 'Internal staff managing SaaS billing, promo codes, renewal radar, payment overrides, and financial reconciliation.',
        ],
        'platform_support' => [
            'name' => 'Platform Support Specialist',
            'description' => 'Internal staff managing support tickets, broadcast announcements, order lookups, and tenant support assistance.',
        ],
        'platform_ops' => [
            'name' => 'Platform Operations Manager',
            'description' => 'Internal staff overseeing tenant lifecycle, module provisioning, and subscription quota governance.',
        ],
        'platform_devops' => [
            'name' => 'Platform DevOps Engineer',
            'description' => 'Internal staff overseeing infrastructure telemetry, queue retries, webhook replays, API keys, and smoke tests.',
        ],
        'platform_auditor' => [
            'name' => 'Platform Compliance Auditor',
            'description' => 'Read-only internal auditor with visibility into analytics, audit trails, security events, sessions, and role matrices.',
        ],
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $now = now();

        $hasPermScope = Schema::hasColumn('permissions', 'scope');
        $hasPermModule = Schema::hasColumn('permissions', 'module_id');
        $hasPermGroup = Schema::hasColumn('permissions', 'group');
        $hasPermSystem = Schema::hasColumn('permissions', 'is_system_default');

        // 1. Idempotently upsert all platform-scoped permissions
        $permissionIdsBySlug = [];
        foreach (self::PLATFORM_PERMISSIONS as $slug => $description) {
            $payload = [
                'name' => $slug,
                'slug' => $slug,
                'description' => $description,
                'updated_at' => $now,
            ];

            if ($hasPermScope) {
                $payload['scope'] = 'platform';
            }
            if ($hasPermModule) {
                $payload['module_id'] = 'platform';
            }
            if ($hasPermGroup) {
                $payload['group'] = 'Platform Control Plane';
            }
            if ($hasPermSystem) {
                $payload['is_system_default'] = true;
            }

            $existing = DB::table('permissions')->where('slug', $slug)->first();
            if (! $existing) {
                $payload['created_at'] = $now;
                $permissionIdsBySlug[$slug] = (int) DB::table('permissions')->insertGetId($payload);
            } else {
                DB::table('permissions')->where('id', $existing->id)->update($payload);
                $permissionIdsBySlug[$slug] = (int) $existing->id;
            }
        }

        $hasRoleScope = Schema::hasColumn('roles', 'scope');
        $hasRoleParent = Schema::hasColumn('roles', 'parent_role');
        $hasRoleUuid = Schema::hasColumn('roles', 'uuid');
        $hasRoleActive = Schema::hasColumn('roles', 'is_active');
        $hasRoleCompany = Schema::hasColumn('roles', 'company_id');

        // 2. Ensure super_admin has scope = 'platform'
        if ($hasRoleScope) {
            DB::table('roles')
                ->where('slug', 'super_admin')
                ->whereNull('tenant_id')
                ->update(['scope' => 'platform', 'updated_at' => $now]);
        }

        // 3. Idempotently upsert the 5 built-in platform operator roles & sync role_permissions
        foreach (self::PLATFORM_ROLES as $slug => $meta) {
            $rolePayload = [
                'name' => $meta['name'],
                'slug' => $slug,
                'description' => $meta['description'],
                'is_system' => true,
                'updated_at' => $now,
            ];

            if ($hasRoleParent) {
                $rolePayload['parent_role'] = 'platform_operator';
            }
            if ($hasRoleScope) {
                $rolePayload['scope'] = 'platform';
            }
            if ($hasRoleActive) {
                $rolePayload['is_active'] = true;
            }

            $existingRole = DB::table('roles')
                ->where('slug', $slug)
                ->whereNull('tenant_id')
                ->first();

            if (! $existingRole) {
                $rolePayload['tenant_id'] = null;
                $rolePayload['created_at'] = $now;
                if ($hasRoleUuid) {
                    $rolePayload['uuid'] = (string) Str::uuid();
                }
                if ($hasRoleCompany) {
                    $rolePayload['company_id'] = null;
                }
                $roleId = (int) DB::table('roles')->insertGetId($rolePayload);
            } else {
                DB::table('roles')->where('id', $existingRole->id)->update($rolePayload);
                $roleId = (int) $existingRole->id;
            }

            // Sync pivot rows in role_permissions
            $targetPermSlugs = self::DEFAULT_ROLE_PERMISSIONS[$slug] ?? [];
            $targetPermIds = [];
            foreach ($targetPermSlugs as $permSlug) {
                if (isset($permissionIdsBySlug[$permSlug])) {
                    $targetPermIds[] = $permissionIdsBySlug[$permSlug];
                }
            }

            if (empty($targetPermIds)) {
                DB::table('role_permissions')->where('role_id', $roleId)->delete();
            } else {
                DB::table('role_permissions')
                    ->where('role_id', $roleId)
                    ->whereNotIn('permission_id', $targetPermIds)
                    ->delete();

                $existingPermIds = DB::table('role_permissions')
                    ->where('role_id', $roleId)
                    ->pluck('permission_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $missingPermIds = array_diff($targetPermIds, $existingPermIds);
                if (! empty($missingPermIds)) {
                    $rows = array_map(
                        static fn (int $permId): array => [
                            'role_id' => $roleId,
                            'permission_id' => $permId,
                        ],
                        array_values($missingPermIds)
                    );
                    DB::table('role_permissions')->insert($rows);
                }
            }
        }
    }
}
