<?php

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Http\Requests\Tenant\UpdateModulesRequest;
use App\Services\ModuleEntitlementService;
use App\Services\TenantAccess;
use App\Services\UserAuthorizationService;
use App\Support\SchemaGuard;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * [BD-0080] Per-Tenant Module Entitlements & Subscription Tiers Controller
 *
 * @ticket BD-0080
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/TenantModuleController.php
 *
 * @related-model DB table tenant_modules, App\Models\Organization\Tenant
 *
 * @entry-point TenantModuleController::index(), updateModule()
 *
 * @routes
 *  - GET /api/v1/tenants/{tenant_id}/modules
 *  - PUT /api/v1/tenants/{tenant_id}/modules
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * Step 1 (Tenant Subscription Verification): Inspects tenant subscription plan tier (Basic, Professional, Enterprise).
 * Step 2 (Module Entitlement Resolution): Queries tenant_modules table to verify active feature licenses.
 * Step 3 (Add-on Module Provisioning): Activates premium modules (KDS, Advanced Loyalty, Table Reservations).
 * Step 4 (Feature Gatekeeper Enforcement): Enforces API route access blocking if requested module is not licensed.
 * Step 5 (Expiration & Grace Period Handling): Manages automated module suspension upon subscription expiration.
 */
class TenantModuleController extends Controller
{
    /**
     * Get active module licenses for a tenant.
     * GET /api/v1/tenants/modules
     */
    public function index(Request $request)
    {
        $tenantId = $request->query('tenant_id');
        $orgName = $request->query('org_name');
        $authUser = $request->user();

        // Standalone user without tenant or unauthenticated
        if (! $authUser) {
            return response()->json([
                'success' => true,
                'modules' => [],
            ]);
        }

        $query = DB::table('tenants');

        if (UserAuthorizationService::hasPlatformSuperAdminRole($authUser)) {
            if ($tenantId) {
                $query->where('id', $tenantId);
            } elseif ($orgName) {
                $query->where('name', $orgName);
            } elseif ($authUser->tenant_id) {
                $query->where('id', $authUser->tenant_id);
            } else {
                return response()->json([
                    'success' => true,
                    'modules' => [],
                ]);
            }
        } else {
            // Non-super-admin is STRICTLY scoped to their own tenant
            if (! $authUser->tenant_id) {
                return response()->json([
                    'success' => true,
                    'tenant_id' => null,
                    'tenant_name' => null,
                    'modules' => [],
                ]);
            }
            $query->where('id', $authUser->tenant_id);
        }

        $tenant = $query->first();

        if (! $tenant) {
            return response()->json([
                'success' => false,
                'modules' => [],
                'message' => 'Tenant not found.',
            ], 404);
        }

        $entitlements = app(ModuleEntitlementService::class);
        $authorizedModules = $entitlements->getAuthorizedModules((int) $tenant->id);

        $modules = [];
        if (SchemaGuard::hasTable('tenant_modules')) {
            $modules = DB::table('tenant_modules')
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->pluck('module_id')
                ->map(fn ($id) => strtolower((string) $id))
                ->all();
        }

        if (empty($modules)) {
            $rawModules = $tenant->enabled_modules;
            if (is_string($rawModules)) {
                $rawModules = json_decode($rawModules, true);
            }
            if (is_array($rawModules)) {
                $modules = array_map(fn ($id) => strtolower((string) $id), $rawModules);
            }
        }

        // Enforce verified paid/core entitlements from ModuleEntitlementService as single source of truth
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($authUser)) {
            $modules = array_values(array_intersect($modules, $authorizedModules));
        }

        // Expand with canonical aliases so frontend checks pass seamlessly
        $expanded = [];
        $reverseAliasMap = [
            'pos-management' => ['pos', 'pos-management'],
            'inventory-suite' => ['inventory', 'inventory-suite'],
            'financial-management' => ['finance', 'financial-management'],
            'staff-hrm' => ['hrm', 'staff-hrm'],
            'crm-loyalty' => ['crm', 'crm-loyalty'],
            'meeting-management' => ['meetings', 'meeting-management'],
            'shop-storefront' => ['shop', 'shop-storefront'],
            'bill-subscription' => ['bill-subscription'],
        ];

        foreach ($modules as $mod) {
            if (isset($reverseAliasMap[$mod])) {
                foreach ($reverseAliasMap[$mod] as $alias) {
                    $expanded[] = $alias;
                }
            } else {
                $expanded[] = $mod;
            }
        }

        return response()->json([
            'success' => true,
            'tenant_id' => $tenant->id,
            'tenant_name' => $tenant->name,
            'modules' => array_values(array_unique($expanded)),
        ]);
    }

    /**
     * Update module license entitlements for a tenant.
     * PUT /api/v1/tenants/modules
     */
    public function update(UpdateModulesRequest $request)
    {
        abort_unless(TenantAccess::isAdmin($request->user()), 403);

        $tenantId = $request->input('tenant_id');
        $orgName = $request->input('org_name');
        $authUser = $request->user();

        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $query = DB::table('tenants');

        $platformAdmin = UserAuthorizationService::hasPlatformSuperAdminRole($authUser);
        if ($platformAdmin) {
            if ($tenantId) {
                $query->where('id', $tenantId);
            } elseif ($orgName) {
                $query->where('name', $orgName);
            } elseif ($authUser->tenant_id) {
                $query->where('id', $authUser->tenant_id);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Please provide a valid tenant_id or org_name.',
                ], 422);
            }
        } else {
            if (! $authUser->tenant_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'No active organization to update modules.',
                ], 403);
            }
            $query->where('id', $authUser->tenant_id);
        }

        $tenant = $query->first();

        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found to update module entitlements.',
            ], 404);
        }

        $rawModules = (array) $request->input('modules', []);

        // Canonical alias mapping to valid platform_modules IDs
        $aliasMap = [
            'pos' => 'pos-management',
            'pos-terminal' => 'pos-management',
            'pos-management' => 'pos-management',
            'kds' => 'pos-management',
            'cfd' => 'pos-management',
            'inventory' => 'inventory-suite',
            'inventory-suite' => 'inventory-suite',
            'operations-service' => 'inventory-suite',
            'finance' => 'financial-management',
            'financial-management' => 'financial-management',
            'accounting' => 'financial-management',
            'hrm' => 'staff-hrm',
            'staff-hrm' => 'staff-hrm',
            'crm' => 'crm-loyalty',
            'crm-loyalty' => 'crm-loyalty',
            'meetings' => 'meeting-management',
            'meeting' => 'meeting-management',
            'meeting-management' => 'meeting-management',
            'mms' => 'meeting-management',
            'shop' => 'shop-storefront',
            'shop-storefront' => 'shop-storefront',
            'bill-subscription' => 'bill-subscription',
            'subscription' => 'bill-subscription',
        ];

        $validPlatformIds = DB::table('platform_modules')->where('is_active', true)->pluck('id')->all();

        $modules = [];
        foreach ($rawModules as $mod) {
            $resolved = $aliasMap[$mod] ?? $mod;
            if (in_array($resolved, $validPlatformIds, true)) {
                $modules[] = $resolved;
            }
        }
        $modules = array_values(array_unique($modules));

        $denialResponse = null;

        DB::transaction(function () use ($tenant, $modules, $platformAdmin, $authUser, $request, &$denialResponse) {
            $tenant = DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->first();
            abort_unless($tenant, 404, 'Tenant not found to update module entitlements.');

            if (! $platformAdmin) {
                $denial = $this->checkAssignableModules($tenant, $modules);
                if ($denial !== null) {
                    $denialResponse = $denial;

                    return;
                }
            }

            $oldModules = json_decode($tenant->enabled_modules ?? '[]', true) ?: [];
            DB::table('tenants')->where('id', $tenant->id)->update([
                'enabled_modules' => json_encode($modules),
                'updated_at' => now(),
            ]);

            if (SchemaGuard::hasTable('tenant_modules')) {
                DB::table('tenant_modules')->where('tenant_id', $tenant->id)->update(['is_active' => false]);
                foreach ($modules as $modId) {
                    DB::table('tenant_modules')->updateOrInsert(
                        ['tenant_id' => $tenant->id, 'module_id' => $modId],
                        [
                            'is_active' => true,
                            'activated_by' => $authUser->id,
                            'activated_at' => now(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]
                    );
                }
            }

            if ($authUser && class_exists(AuditLogController::class)) {
                AuditLogController::log(
                    $authUser->id,
                    $authUser->name,
                    'tenant.module_entitlements_changed',
                    'tenants',
                    $request->ip(),
                    [
                        'tenant_id' => $tenant->id,
                        'tenant_name' => $tenant->name,
                        'modules' => $modules,
                        'old_value' => ['enabled_modules' => $oldModules],
                        'new_value' => ['enabled_modules' => $modules],
                        'request_id' => $request->attributes->get('request_id'),
                        'trace_id' => $request->attributes->get('trace_id'),
                    ],
                    $tenant->id
                );
            }
        }, 3);

        if ($denialResponse !== null) {
            return response()->json($denialResponse, 403);
        }

        app(ModuleEntitlementService::class)->invalidateTenantCache((int) $tenant->id);

        // Expand for frontend response
        $expanded = [];
        $reverseAliasMap = [
            'pos-management' => ['pos', 'pos-management'],
            'inventory-suite' => ['inventory', 'inventory-suite'],
            'financial-management' => ['finance', 'financial-management'],
            'staff-hrm' => ['hrm', 'staff-hrm'],
            'crm-loyalty' => ['crm', 'crm-loyalty'],
            'meeting-management' => ['meetings', 'meeting-management'],
            'shop-storefront' => ['shop', 'shop-storefront'],
            'bill-subscription' => ['bill-subscription'],
        ];

        foreach ($modules as $mod) {
            if (isset($reverseAliasMap[$mod])) {
                foreach ($reverseAliasMap[$mod] as $alias) {
                    $expanded[] = $alias;
                }
            } else {
                $expanded[] = $mod;
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Successfully updated module licenses for {$tenant->name}.",
            'tenant_id' => $tenant->id,
            'tenant_name' => $tenant->name,
            'modules' => array_values(array_unique($expanded)),
        ]);
    }

    /**
     * Validate every requested module against core modules and active/grace paid subscriptions.
     *
     * @param  array<int, string>  $requestedModules
     * @return array{success: false, code: string, message: string, module: string}|null
     */
    private function checkAssignableModules(object $tenant, array $requestedModules): ?array
    {
        $now = now()->utc();
        $coreModules = DB::table('platform_modules')
            ->where('is_active', true)
            ->where('is_core', true)
            ->pluck('id')
            ->map(fn ($id) => strtolower((string) $id))
            ->all();

        [$paidAllowed] = app(ModuleEntitlementService::class)->resolveTenantEntitlementsFromDb((int) $tenant->id, $now);

        // If tenant has only legacy (plan_type IS NULL) subscriptions, keep legacy assignable check
        $hasTypedSubs = SchemaGuard::hasColumn('tenant_subscriptions', 'plan_type')
            && DB::table('tenant_subscriptions')
                ->where('tenant_id', $tenant->id)
                ->whereIn('plan_type', ['module', 'family'])
                ->exists();

        if (! $hasTypedSubs) {
            $legacySub = DB::table('tenant_subscriptions')
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', ['active', 'past_due'])
                ->orderByDesc('id')
                ->first();
            $legacyModules = [];
            if ($legacySub && (empty($legacySub->grace_period_ends_at) || Carbon::parse($legacySub->grace_period_ends_at)->utc()->gt($now))) {
                if ($legacySub->entitlements_json !== null) {
                    $legacyModules = json_decode((string) $legacySub->entitlements_json, true) ?: [];
                } elseif ($legacySub->plan_id) {
                    $legacyModules = DB::table('subscription_plan_modules')->where('plan_id', $legacySub->plan_id)->pluck('module_id')->all();
                }
            }
            $allowed = array_values(array_unique(array_merge($coreModules, array_map('strtolower', $legacyModules))));
        } else {
            $allowed = array_values(array_unique(array_merge($coreModules, array_map('strtolower', $paidAllowed))));
        }

        $disallowed = array_values(array_diff(array_map('strtolower', $requestedModules), $allowed));
        if (empty($disallowed)) {
            return null;
        }

        $blockedModule = $disallowed[0];

        // Distinguish never-paid/pending vs expired grace period vs not subscribed to this module
        $hasAnyVerifiedPayment = SchemaGuard::hasTable('subscription_payments')
            && DB::table('subscription_payments as sp')
                ->join('tenant_subscriptions as ts', 'ts.id', '=', 'sp.tenant_subscription_id')
                ->where('ts.tenant_id', $tenant->id)
                ->whereNotNull('sp.applied_at')
                ->exists();

        $hasAnyActiveOrGraceSub = ! empty($paidAllowed) || DB::table('tenant_subscriptions')
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['active', 'past_due'])
            ->where(fn ($q) => $q->whereNull('grace_period_ends_at')->orWhere('grace_period_ends_at', '>', $now))
            ->exists();

        if (! $hasAnyVerifiedPayment && ! $hasAnyActiveOrGraceSub) {
            return [
                'success' => false,
                'code' => 'PAYMENT_REQUIRED',
                'message' => 'Please complete payment to activate this module.',
                'module' => $blockedModule,
            ];
        }

        $hasExpiredForModule = SchemaGuard::hasTable('subscription_entitlements')
            && DB::table('tenant_subscriptions as ts')
                ->join('subscription_entitlements as se', 'se.tenant_subscription_id', '=', 'ts.id')
                ->where('ts.tenant_id', $tenant->id)
                ->where('se.module_id', $blockedModule)
                ->where(function ($q) use ($now) {
                    $q->where('ts.status', 'suspended')
                        ->orWhere(fn ($g) => $g->whereNotNull('ts.grace_period_ends_at')->where('ts.grace_period_ends_at', '<=', $now));
                })
                ->exists();

        if ($hasExpiredForModule) {
            return [
                'success' => false,
                'code' => 'SUBSCRIPTION_EXPIRED',
                'message' => 'Your subscription for this module has expired. Please renew to restore access.',
                'module' => $blockedModule,
            ];
        }

        return [
            'success' => false,
            'code' => 'MODULE_NOT_SUBSCRIBED',
            'message' => 'Your subscription does not include this module.',
            'module' => $blockedModule,
        ];
    }
}
