<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Models\Auth\User;
use App\Models\Organization\Outlet;
use App\Models\Organization\Tenant;
use App\Services\InternalOperationsService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * SuperAdmin Phase 2 Platform Operations (#44-#48).
 */
class SuperAdminPhase2Controller extends Controller
{
    public function __construct(
        protected InternalOperationsService $operationsClient
    ) {}

    /**
     * BE #44: Automated Redis AOF Health & Horizon Queue Self-Healing Monitor API.
     * GET /api/v1/super-admin/infrastructure/redis-health
     */
    public function redisHealth(): JsonResponse
    {
        $authRedis = ['status' => 'degraded', 'aof_enabled' => null, 'used_memory_human' => null];
        try {
            $pong = Redis::connection()->ping();
            $info = Redis::connection()->info('persistence');
            $memInfo = Redis::connection()->info('memory');
            $authRedis = [
                'status' => $pong ? 'healthy' : 'degraded',
                'aof_enabled' => isset($info['aof_enabled']) ? (bool) $info['aof_enabled'] : null,
                'used_memory_human' => $memInfo['used_memory_human'] ?? null,
            ];
        } catch (\Throwable) {
            try {
                $probe = 'redis_health_probe:'.Str::random(8);
                Cache::put($probe, '1', 5);
                $authRedis['status'] = Cache::get($probe) === '1' ? 'degraded' : 'unavailable';
            } catch (\Throwable) {
                $authRedis['status'] = 'unavailable';
            }
        }

        $schedulerLastSeen = null;
        try {
            $schedulerLastSeen = Cache::get('monitoring:auth:scheduler:last_seen');
        } catch (\Throwable) {
        }

        $opsStatus = 'unknown';
        $opsResponse = $this->operationsClient->get('internal/diagnostics/metrics');
        if ($opsResponse && $opsResponse->successful()) {
            $opsStatus = (string) ($opsResponse->json('data.service.status') ?? 'healthy');
        }

        $overall = ($authRedis['status'] === 'healthy' && in_array($opsStatus, ['healthy', 'unknown'], true))
            ? 'healthy'
            : 'degraded';

        return response()->json([
            'success' => true,
            'data' => [
                'overall_status' => $overall,
                'auth_redis' => $authRedis,
                'operations_service' => ['status' => $opsStatus],
                'horizon' => [
                    'scheduler_last_seen' => $schedulerLastSeen,
                    'queue_connection' => (string) config('queue.default', 'sync'),
                ],
                'checked_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * BE #45: Public Platform Status & SLA Uptime Page API (anonymized, no tenant/PII leaks).
     * GET /api/v1/public/status
     */
    public function publicStatus(): JsonResponse
    {
        $dbUp = false;
        try {
            DB::select('SELECT 1');
            $dbUp = true;
        } catch (\Throwable) {
        }

        $maintenanceActive = false;
        try {
            if (Schema::hasTable('platform_maintenance_settings')) {
                $maintenanceActive = (bool) DB::table('platform_maintenance_settings')->where('is_enabled', true)->exists();
            }
        } catch (\Throwable) {
        }

        $incidents = [];
        if (Schema::hasTable('platform_status_incidents')) {
            $incidents = DB::table('platform_status_incidents')
                ->orderByDesc('started_at')
                ->limit(10)
                ->get(['uuid', 'title', 'service', 'severity', 'status', 'message', 'started_at', 'resolved_at'])
                ->all();
        }

        $opsServiceStatus = $maintenanceActive ? 'maintenance' : 'unknown';
        if (! $maintenanceActive && $this->operationsClient->isConfigured()) {
            $opsServiceStatus = Cache::remember('public_status:ops_service', 30, function (): string {
                $resp = $this->operationsClient->get('internal/diagnostics/metrics');
                if (! $resp || ! $resp->successful()) {
                    return 'degraded';
                }

                return match ((string) ($resp->json('data.service.status') ?? 'unknown')) {
                    'healthy' => 'operational',
                    'degraded' => 'degraded',
                    'unhealthy' => 'outage',
                    default => 'unknown',
                };
            });
        }

        $overallStatus = ! $dbUp ? 'major_outage' : ($maintenanceActive ? 'maintenance' : ($opsServiceStatus === 'outage' ? 'partial_outage' : 'operational'));

        return response()->json([
            'success' => true,
            'data' => [
                'overall_status' => $overallStatus,
                'services' => [
                    ['name' => 'Authentication & Identity', 'status' => $dbUp ? ($maintenanceActive ? 'maintenance' : 'operational') : 'outage'],
                    ['name' => 'API Gateway', 'status' => 'operational'],
                    ['name' => 'POS & Inventory Operations', 'status' => $opsServiceStatus],
                ],
                'incidents' => $incidents,
                'updated_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * BE #46: Automated Tenant Quota & Overage Alert Engine.
     * POST /api/v1/super-admin/quotas/check-overages
     */
    public function checkQuotaOverages(Request $request): JsonResponse
    {
        $tenants = DB::table('tenants')->where('status', 'active')->get(['id', 'name', 'max_outlets', 'max_users']);
        $tenantIds = $tenants->pluck('id')->all();

        $outletCounts = empty($tenantIds)
            ? collect()
            : DB::table('outlets')
                ->whereIn('tenant_id', $tenantIds)
                ->selectRaw('tenant_id, COUNT(*) as cnt')
                ->groupBy('tenant_id')
                ->pluck('cnt', 'tenant_id');

        $userCounts = empty($tenantIds)
            ? collect()
            : DB::table('tenant_users')
                ->whereIn('tenant_id', $tenantIds)
                ->where('status', 'active')
                ->selectRaw('tenant_id, COUNT(*) as cnt')
                ->groupBy('tenant_id')
                ->pluck('cnt', 'tenant_id');

        $triggered = [];

        foreach ($tenants as $tenant) {
            $checks = [
                'outlets' => [
                    'usage' => (int) ($outletCounts->get($tenant->id, 0)),
                    'limit' => max(1, (int) ($tenant->max_outlets ?? 1)),
                ],
                'users' => [
                    'usage' => (int) ($userCounts->get($tenant->id, 0)),
                    'limit' => max(1, (int) ($tenant->max_users ?? 5)),
                ],
            ];

            foreach ($checks as $resource => $metric) {
                $pct = (int) floor(($metric['usage'] / $metric['limit']) * 100);
                $threshold = $pct >= 100 ? 100 : ($pct >= 95 ? 95 : ($pct >= 80 ? 80 : null));
                if ($threshold === null) {
                    continue;
                }

                DB::table('tenant_quota_alerts')->updateOrInsert(
                    ['tenant_id' => $tenant->id, 'resource' => $resource, 'threshold_pct' => $threshold],
                    [
                        'usage_count' => $metric['usage'],
                        'limit_count' => $metric['limit'],
                        'status' => 'active',
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );

                $triggered[] = [
                    'tenant_id' => (int) $tenant->id,
                    'tenant_name' => (string) $tenant->name,
                    'resource' => $resource,
                    'threshold_pct' => $threshold,
                    'usage_count' => $metric['usage'],
                    'limit_count' => $metric['limit'],
                ];
            }
        }

        $actor = $request->user();
        if ($actor) {
            AuditLogController::log($actor->id, $actor->name ?? 'super_admin', 'super_admin.quotas_checked', 'super_admin', $request->ip(), ['alerts_count' => count($triggered)]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'scanned_tenants' => $tenants->count(),
                'alerts_triggered' => count($triggered),
                'alerts' => $triggered,
            ],
        ]);
    }

    /**
     * BE #47: White-Label Tenant Provisioning Wizard API.
     * POST /api/v1/super-admin/tenants/provision-wizard
     */
    public function provisionWizard(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_name' => ['required', 'string', 'min:2', 'max:150'],
            'currency' => ['nullable', 'string', 'size:3'],
            'owner_name' => ['required', 'string', 'min:2', 'max:120'],
            'owner_email' => ['required', 'email:rfc', 'unique:users,email'],
            'owner_password' => ['required', 'string', 'min:8', 'max:128'],
            'outlet_name' => ['required', 'string', 'min:2', 'max:150'],
            'outlet_code' => ['nullable', 'string', 'max:40'],
            'plan_id' => ['nullable', 'integer', 'exists:subscription_plans,id'],
            'module_keys' => ['nullable', 'array'],
            'module_keys.*' => ['string', 'max:64'],
            'custom_domain' => [
                'nullable',
                'string',
                'max:190',
                'regex:/^(?=.{4,190}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i',
                'unique:tenant_domains,domain',
            ],
        ]);

        $actor = $request->user();

        try {
            $result = DB::transaction(function () use ($validated) {
                $plan = ! empty($validated['plan_id'])
                    ? DB::table('subscription_plans')->where('id', (int) $validated['plan_id'])->first()
                    : null;
                $features = $plan && is_string($plan->features_json ?? null) ? (json_decode($plan->features_json, true) ?: []) : [];
                $tier = (string) ($features['tier_code'] ?? $plan?->slug ?? 'business_runner');

                $slug = Str::slug($validated['tenant_name']);
                if (DB::table('tenants')->where('slug', $slug)->exists()) {
                    $slug .= '-'.Str::lower(Str::random(4));
                }

                $tenant = Tenant::create([
                    'uuid' => (string) Str::uuid(),
                    'name' => $validated['tenant_name'],
                    'slug' => $slug,
                    'email' => $validated['owner_email'],
                    'currency' => strtoupper((string) ($validated['currency'] ?? $plan?->currency ?? 'USD')),
                    'client_tier' => $tier,
                    'status' => 'active',
                    'max_outlets' => (int) ($plan?->max_outlets ?? 5),
                    'max_registers' => (int) ($plan?->max_registers ?? 10),
                    'max_users' => (int) ($plan?->max_users ?? 25),
                ]);

                $owner = User::create([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenant->id,
                    'name' => $validated['owner_name'],
                    'email' => $validated['owner_email'],
                    'password' => Hash::make($validated['owner_password']),
                    'role' => 'organization',
                    'is_active' => true,
                ]);

                $tenant->update(['owner_user_id' => $owner->id]);

                $outlet = Outlet::create([
                    'tenant_id' => $tenant->id,
                    'name' => $validated['outlet_name'],
                    'code' => $validated['outlet_code'] ?? ('BR-'.Str::upper(Str::random(4))),
                    'is_active' => true,
                ]);

                $requestedModules = array_unique(array_map('strtolower', $validated['module_keys'] ?? ($features['module_keys'] ?? ['pos'])));
                $validModules = Schema::hasTable('platform_modules')
                    ? DB::table('platform_modules')->whereIn('id', $requestedModules)->pluck('id')->all()
                    : [];
                foreach ($validModules as $mod) {
                    DB::table('tenant_modules')->updateOrInsert(
                        ['tenant_id' => $tenant->id, 'module_id' => $mod],
                        ['is_active' => true, 'activated_at' => now(), 'created_at' => now(), 'updated_at' => now()]
                    );
                }
                if (! empty($validModules)) {
                    $tenant->update(['enabled_modules' => array_values($validModules)]);
                }

                if ($plan) {
                    DB::table('tenant_subscriptions')->insert([
                        'uuid' => (string) Str::uuid(),
                        'tenant_id' => $tenant->id,
                        'plan_id' => $plan->id,
                        'plan_name' => $plan->slug ?? $plan->name,
                        'status' => 'active',
                        'agreed_price' => $plan->price ?? 0,
                        'price' => $plan->price ?? 0,
                        'currency' => strtoupper((string) ($plan->currency ?? 'USD')),
                        'billing_cycle' => $plan->billing_cycle ?? 'monthly',
                        'entitlements_json' => json_encode(array_values($validModules)),
                        'max_outlets' => (int) ($plan->max_outlets ?? 5),
                        'max_registers' => (int) ($plan->max_registers ?? 10),
                        'max_users' => (int) ($plan->max_users ?? 25),
                        'starts_at' => now(),
                        'expires_at' => now()->addMonth(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                if (! empty($validated['custom_domain']) && Schema::hasTable('tenant_domains')) {
                    DB::table('tenant_domains')->insert([
                        'tenant_id' => $tenant->id,
                        'domain' => strtolower(trim($validated['custom_domain'])),
                        'cname_target' => 'cname.codebridges.cloud',
                        'verification_token' => 'cb-verify-'.Str::random(24),
                        'is_verified' => false,
                        'ssl_status' => 'pending',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return [
                    'tenant_id' => $tenant->id,
                    'tenant_uuid' => $tenant->uuid,
                    'owner_id' => $owner->id,
                    'outlet_id' => $outlet->id,
                    'client_tier' => $tier,
                ];
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json([
                'success' => false,
                'message' => 'Custom domain or email is already registered.',
            ], 422);
        }

        if ($actor) {
            AuditLogController::log($actor->id, $actor->name ?? 'super_admin', 'super_admin.tenant_wizard_provisioned', 'super_admin', $request->ip(), $result);
        }

        return response()->json([
            'success' => true,
            'message' => 'Tenant provisioned atomically.',
            'data' => $result,
        ], 201);
    }

    /**
     * BE #48: Cross-Tenant Data Retention & Archive Pruning Policy (GET).
     * GET /api/v1/super-admin/retention-policies
     */
    public function getRetentionPolicies(): JsonResponse
    {
        $defaults = [
            ['domain' => 'audit_logs', 'retention_days' => 365, 'archive_before_delete' => true, 'is_enabled' => true],
            ['domain' => 'api_request_logs', 'retention_days' => 90, 'archive_before_delete' => true, 'is_enabled' => true],
            ['domain' => 'security_events', 'retention_days' => 180, 'archive_before_delete' => true, 'is_enabled' => true],
            ['domain' => 'inactive_tenants', 'retention_days' => 365, 'archive_before_delete' => true, 'is_enabled' => false],
        ];

        $stored = DB::table('platform_retention_policies')->get()->keyBy('domain');
        $policies = array_map(function (array $def) use ($stored) {
            $row = $stored->get($def['domain']);

            return $row ? [
                'domain' => (string) $row->domain,
                'retention_days' => (int) $row->retention_days,
                'archive_before_delete' => (bool) $row->archive_before_delete,
                'is_enabled' => (bool) $row->is_enabled,
                'last_pruned_at' => $row->last_pruned_at,
            ] : $def + ['last_pruned_at' => null];
        }, $defaults);

        return response()->json(['success' => true, 'data' => $policies]);
    }

    /**
     * BE #48: Cross-Tenant Data Retention & Archive Pruning Policy (PUT).
     * PUT /api/v1/super-admin/retention-policies
     */
    public function updateRetentionPolicies(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'policies' => ['required', 'array', 'min:1', 'max:10'],
            'policies.*.domain' => ['required', 'in:audit_logs,api_request_logs,security_events,inactive_tenants'],
            'policies.*.retention_days' => ['required', 'integer', 'min:7', 'max:3650'],
            'policies.*.archive_before_delete' => ['nullable', 'boolean'],
            'policies.*.is_enabled' => ['nullable', 'boolean'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $actor = $request->user();
        $dryRunPreview = [];

        foreach ($validated['policies'] as $policy) {
            $cutoff = now()->subDays((int) $policy['retention_days']);
            if ($policy['domain'] === 'inactive_tenants') {
                $eligible = DB::table('tenants')->where('status', 'suspended')->where('updated_at', '<', $cutoff)->count();
            } else {
                $eligible = Schema::hasTable($policy['domain'])
                    ? DB::table($policy['domain'])->where('created_at', '<', $cutoff)->count()
                    : 0;
            }
            $dryRunPreview[$policy['domain']] = $eligible;

            if (empty($validated['dry_run'])) {
                DB::table('platform_retention_policies')->updateOrInsert(
                    ['domain' => $policy['domain']],
                    [
                        'retention_days' => (int) $policy['retention_days'],
                        'archive_before_delete' => (bool) ($policy['archive_before_delete'] ?? true),
                        'is_enabled' => (bool) ($policy['is_enabled'] ?? true),
                        'updated_by' => $actor?->id,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }
        }

        if ($actor && empty($validated['dry_run'])) {
            AuditLogController::log($actor->id, $actor->name ?? 'super_admin', 'super_admin.retention_policies_updated', 'super_admin', $request->ip(), ['domains' => array_column($validated['policies'], 'domain')]);
        }

        return response()->json([
            'success' => true,
            'dry_run' => (bool) ($validated['dry_run'] ?? false),
            'eligible_for_pruning' => $dryRunPreview,
            'data' => $this->getRetentionPolicies()->getData(true)['data'],
        ]);
    }
}
