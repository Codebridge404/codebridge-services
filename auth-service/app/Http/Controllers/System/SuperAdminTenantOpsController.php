<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: BE-07 / BE-08 / BE-39 / BE-41 - SuperAdmin Impersonation, Trial Override, Tenant Export & Domains
 */

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Models\Auth\UserSession;
use App\Models\Organization\TenantSubscription;
use App\Models\Security\SecurityEvent;
use App\Services\JwtService;
use App\Services\ModuleEntitlementService;
use App\Services\SharedSecurityStateService;
use App\Services\TenantDomainVerifier;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SuperAdminTenantOpsController extends Controller
{
    /**
     * Resolve a tenant record by numeric ID or UUID.
     */
    private function resolveTenant(string $identifier): ?object
    {
        if (ctype_digit($identifier)) {
            return DB::table('tenants')->where('id', (int) $identifier)->first();
        }

        if (Str::isUuid($identifier)) {
            return DB::table('tenants')->where('uuid', $identifier)->first();
        }

        return null;
    }

    /**
     * BE #7: Secure short-lived (15 min) tenant impersonation JWT.
     * POST /api/v1/super-admin/impersonate/{tenant_id}
     */
    public function impersonate(Request $request, string $tenantId, JwtService $jwtService): JsonResponse
    {
        $actor = $request->user();
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $tenant = $this->resolveTenant($tenantId);
        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found.',
            ], 404);
        }

        $reason = isset($validated['reason']) ? trim((string) $validated['reason']) : null;
        $now = time();
        $ttlSeconds = 15 * 60;
        $expiresAt = $now + $ttlSeconds;

        // The platform actor has no tenant membership. Bind the target in the session
        // scope without granting a tenant_users membership or issuing a refresh token.
        $session = UserSession::create([
            'user_id' => $actor->id,
            'api_client_id' => $request->attributes->get('api_client_id'),
            'device_name' => 'Tenant support',
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500),
            'permissions' => ['support.read:'.$tenant->id],
            'last_seen_at' => now(),
            'expires_at' => Carbon::createFromTimestamp($expiresAt),
        ]);

        $extraClaims = [
            'aud' => JwtService::SUPPORT_AUDIENCE,
            'sid' => $session->uuid,
            'role' => 'viewer',
            'permissions' => [],
            'outlet_id' => null,
            'department_id' => null,
            'token_use' => 'access',
            'impersonation' => true,
            'impersonated_by' => (int) $actor->id,
            'tenant_id' => (int) $tenant->id,
            'exp' => $expiresAt,
        ];
        if (! empty($tenant->uuid)) {
            $extraClaims['tenant_uuid'] = (string) $tenant->uuid;
        }

        $accessToken = $jwtService->generateTokenForUser($actor, $extraClaims);

        $auditPayload = [
            'session_id' => $session->id,
            'tenant_id' => (int) $tenant->id,
            'tenant_uuid' => $tenant->uuid,
            'tenant_name' => $tenant->name,
            'impersonated_by' => (int) $actor->id,
            'expires_at' => Carbon::createFromTimestamp($expiresAt)->toIso8601String(),
            'reason' => $reason,
        ];

        AuditLogController::log(
            $actor->id,
            (string) ($actor->name ?? $actor->email ?? 'super_admin'),
            'super_admin.impersonation_started',
            'security',
            $request->ip(),
            $auditPayload,
            (int) $tenant->id
        );

        if (class_exists(SecurityEvent::class) && Schema::hasTable('security_events')) {
            try {
                SecurityEvent::record(
                    eventType: 'tenant_impersonation',
                    ruleCode: 'SUPER_ADMIN_IMPERSONATE',
                    summary: "Super admin {$actor->id} started 15m impersonation for tenant {$tenant->id}",
                    severity: 'high',
                    outcome: 'allowed',
                    confidence: 'verified',
                    userId: (int) $actor->id,
                    tenantId: (int) $tenant->id,
                    request: $request,
                    metadata: $auditPayload,
                    statusCode: 200
                );
            } catch (\Throwable) {
                // Do not block impersonation if secondary security event insert fails
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Short-lived impersonation token issued.',
            'data' => [
                'access_token' => $accessToken,
                'token_type' => 'Bearer',
                'expires_in' => $ttlSeconds,
                'expires_at' => Carbon::createFromTimestamp($expiresAt)->toIso8601String(),
                'impersonation' => true,
                'impersonated_by' => (int) $actor->id,
                'tenant' => [
                    'id' => (int) $tenant->id,
                    'uuid' => $tenant->uuid,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'status' => $tenant->status,
                ],
            ],
        ]);
    }

    /**
     * BE #8: Manual trial duration override with mandatory reason & audit trail.
     * PUT /api/v1/super-admin/tenants/{id}/trial
     */
    public function overrideTrial(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();
        $validated = $request->validate([
            'days' => ['required_without:trial_ends_at', 'nullable', 'integer', 'min:1', 'max:180'],
            'trial_ends_at' => ['required_without:days', 'nullable', 'date', 'after:now', 'before_or_equal:'.now()->addDays(180)->toIso8601String()],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $tenant = $this->resolveTenant($id);
        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found.',
            ], 404);
        }

        $newTrialEndsAt = ! empty($validated['trial_ends_at'])
            ? Carbon::parse($validated['trial_ends_at'])->utc()
            : now()->addDays((int) $validated['days'])->utc();

        $result = DB::transaction(function () use ($tenant, $newTrialEndsAt, $validated, $actor) {
            $tenant = DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->first();
            $oldTenantTrial = $tenant->trial_ends_at;
            $subscription = TenantSubscription::preferred()
                ->where('tenant_id', $tenant->id)->lockForUpdate()->toBase()->first();
            $status = ($subscription->status ?? null) === 'active' ? 'active' : 'trial';
            $version = $tenant->status_version + 1;
            DB::table('tenants')->where('id', $tenant->id)->update([
                'trial_ends_at' => $newTrialEndsAt, 'status' => $status,
                'status_version' => $version, 'updated_at' => now(),
            ]);
            DB::afterCommit(function () use ($tenant, $status, $version) {
                SharedSecurityStateService::publishTenantStatus($tenant->id, $status, $version);
                app(ModuleEntitlementService::class)->invalidateTenantCache($tenant->id);
            });

            $updatedSubscription = null;
            if ($subscription) {
                $oldStatus = (string) $subscription->status;
                $newStatus = $status;

                $subUpdate = [
                    'status' => $newStatus,
                    'cancelled_at' => null,
                    'expires_at' => $status === 'active' && $subscription->expires_at
                        ? Carbon::parse($subscription->expires_at)->max($newTrialEndsAt) : $newTrialEndsAt,
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('tenant_subscriptions', 'trial_ends_at')) {
                    $subUpdate['trial_ends_at'] = $newTrialEndsAt;
                }
                if (Schema::hasColumn('tenant_subscriptions', 'notes')) {
                    $prefix = trim((string) ($subscription->notes ?? ''));
                    $entry = '[Trial override '.now()->toDateString().']: '.$validated['reason'];
                    $subUpdate['notes'] = $prefix === '' ? $entry : $prefix."\n".$entry;
                }

                DB::table('tenant_subscriptions')
                    ->where('id', (int) $subscription->id)
                    ->where('tenant_id', (int) $tenant->id)
                    ->update($subUpdate);

                if (Schema::hasTable('subscription_billing_events')) {
                    $eventRow = [
                        'tenant_subscription_id' => (int) $subscription->id,
                        'event_type' => 'trial_override',
                        'old_values' => json_encode([
                            'status' => $oldStatus,
                            'expires_at' => $subscription->expires_at,
                            'tenant_trial_ends_at' => $oldTenantTrial,
                        ]),
                        'new_values' => json_encode([
                            'status' => $newStatus,
                            'expires_at' => $subUpdate['expires_at']->toIso8601String(),
                            'tenant_trial_ends_at' => $newTrialEndsAt->toIso8601String(),
                            'reason' => $validated['reason'],
                        ]),
                        'triggered_by' => $actor?->id,
                        'created_at' => now(),
                    ];
                    DB::table('subscription_billing_events')->insert($eventRow);
                }

                $updatedSubscription = DB::table('tenant_subscriptions')
                    ->where('id', (int) $subscription->id)
                    ->first();
            }

            return [
                'tenant_id' => (int) $tenant->id,
                'previous_trial_ends_at' => $oldTenantTrial,
                'trial_ends_at' => $newTrialEndsAt->toIso8601String(),
                'subscription' => $updatedSubscription,
            ];
        });

        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.tenant_trial_overridden',
            'billing',
            $request->ip(),
            [
                'tenant_id' => (int) $tenant->id,
                'trial_ends_at' => $result['trial_ends_at'],
                'previous_trial_ends_at' => $result['previous_trial_ends_at'],
                'reason' => $validated['reason'],
            ],
            (int) $tenant->id
        );

        return response()->json([
            'success' => true,
            'message' => 'Tenant trial period updated.',
            'data' => $result,
        ]);
    }

    /**
     * BE #39: Trigger an encrypted non-secret tenant data export archive.
     * POST /api/v1/super-admin/tenants/{id}/export
     */
    public function exportTenant(Request $request, string $id): JsonResponse
    {
        $tenant = $this->resolveTenant($id);
        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not found.',
            ], 404);
        }

        if (! Schema::hasTable('tenant_data_exports')) {
            return response()->json([
                'success' => false,
                'message' => 'Export storage table is not available.',
            ], 503);
        }

        $tid = (int) $tenant->id;
        $snapshot = [
            'exported_at' => now()->toIso8601String(),
            'tenant_id' => $tid,
            'tenant' => DB::table('tenants')
                ->where('id', $tid)
                ->select(['id', 'uuid', 'name', 'slug', 'client_tier', 'status', 'currency', 'trial_ends_at', 'created_at'])
                ->first(),
            'outlets' => Schema::hasTable('outlets')
                ? DB::table('outlets')->where('tenant_id', $tid)->select(['id', 'uuid', 'name', 'code', 'business_type', 'is_active', 'created_at'])->get()
                : collect(),
            'users' => Schema::hasTable('tenant_users')
                ? DB::table('tenant_users as tu')
                    ->join('users as u', 'tu.user_id', '=', 'u.id')
                    ->where('tu.tenant_id', $tid)
                    ->select(['u.id', 'u.name', 'u.email', 'tu.status', 'u.is_active', 'tu.joined_at'])
                    ->get()
                : collect(),
            'modules' => Schema::hasTable('tenant_modules')
                ? DB::table('tenant_modules')->where('tenant_id', $tid)->select(['module_id', 'is_active', 'activated_at'])->get()
                : collect(),
        ];

        $allowCols = [
            'departments' => ['id', 'name', 'created_at'],
            'roles' => ['id', 'name', 'slug', 'is_system'],
            'tenant_subscriptions' => ['id', 'uuid', 'plan_name', 'status', 'agreed_price', 'currency', 'billing_cycle', 'starts_at', 'expires_at'],
        ];
        foreach ($allowCols as $tbl => $cols) {
            if (Schema::hasTable($tbl) && Schema::hasColumn($tbl, 'tenant_id')) {
                $existing = array_values(array_filter($cols, fn (string $c) => Schema::hasColumn($tbl, $c)));
                if (! empty($existing)) {
                    $snapshot[$tbl] = DB::table($tbl)->where('tenant_id', $tid)->select($existing)->orderBy('id')->get();
                }
            }
        }

        $recordCount = 0;
        foreach (['outlets', 'users', 'modules', 'departments', 'roles', 'tenant_subscriptions'] as $k) {
            $recordCount += is_countable($snapshot[$k] ?? []) ? count($snapshot[$k]) : 0;
        }

        $actor = $request->user();
        $ref = 'EXP-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));
        $exportId = DB::table('tenant_data_exports')->insertGetId([
            'tenant_id' => $tid,
            'reference' => $ref,
            'format' => 'json',
            'status' => 'pending',
            'record_count' => $recordCount,
            'requested_by' => $actor?->id,
            'completed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $export = DB::table('tenant_data_exports')->where('id', $exportId)->where('tenant_id', $tid);
        $filePath = "org-exports/tenant-{$tid}/export-{$exportId}.enc";
        try {
            $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            unset($snapshot);
            if (! Storage::disk('local')->put($filePath, Crypt::encryptString($json))) {
                throw new \RuntimeException('Export write failed.');
            }
            $export->update(['file_path' => $filePath, 'status' => 'ready', 'completed_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            $export->update(['status' => 'failed', 'updated_at' => now()]);

            return response()->json(['success' => false, 'message' => 'Tenant export failed.'], 500);
        }

        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.tenant_export_created',
            'infrastructure',
            $request->ip(),
            [
                'tenant_id' => $tid,
                'export_id' => $exportId,
                'reference' => $ref,
                'record_count' => $recordCount,
            ],
            $tid
        );

        return response()->json([
            'success' => true,
            'message' => 'Encrypted tenant export created.',
            'data' => DB::table('tenant_data_exports')->where('id', $exportId)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    /**
     * BE #41: List custom domains for a tenant.
     * GET /api/v1/super-admin/tenants/{id}/domains
     */
    public function listDomains(string $id): JsonResponse
    {
        $tenant = $this->resolveTenant($id);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Tenant not found.'], 404);
        }

        $domains = DB::table('tenant_domains')
            ->where('tenant_id', (int) $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(function ($row) {
                $row->dns_verified_at = $row->verified_at ?? null;
                $row->ssl_expires_at = $row->ssl_expires_at ?? null;
                $row->is_primary = (bool) ($row->is_primary ?? false);

                return $row;
            });

        return response()->json([
            'success' => true,
            'data' => $domains,
        ]);
    }

    /**
     * BE #41: Register a custom domain for a tenant.
     * POST /api/v1/super-admin/tenants/{id}/domains
     */
    public function storeDomain(Request $request, string $id): JsonResponse
    {
        $tenant = $this->resolveTenant($id);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Tenant not found.'], 404);
        }

        $validated = $request->validate([
            'domain' => ['required', 'string', 'max:253', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD',
                'not_regex:/\.(localhost|local|internal|lan|corp|home|invalid|test|example|onion|arpa|private)$/iD'],
        ]);

        $domain = strtolower(trim((string) $validated['domain']));
        if ($domain === 'codebridges.cloud' || str_ends_with($domain, '.codebridges.cloud')) {
            return response()->json([
                'success' => false,
                'message' => 'Reserved platform domain cannot be registered.',
            ], 422);
        }

        if (DB::table('tenant_domains')->where('domain', $domain)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Domain is already registered.',
            ], 422);
        }

        $tid = (int) $tenant->id;
        try {
            $domainId = DB::table('tenant_domains')->insertGetId([
                'tenant_id' => $tid,
                'domain' => $domain,
                'cname_target' => 'cname.codebridges.cloud',
                'verification_token' => 'cb-verify-'.Str::random(24),
                'is_verified' => false,
                'ssl_status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json([
                'success' => false,
                'message' => 'Domain is already registered.',
            ], 422);
        }

        $actor = $request->user();
        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.domain_added',
            'domains',
            $request->ip(),
            ['tenant_id' => $tid, 'domain_id' => $domainId, 'domain' => $domain],
            $tid
        );

        return response()->json([
            'success' => true,
            'message' => 'Custom domain registered. Add the DNS TXT token to verify ownership.',
            'data' => DB::table('tenant_domains')->where('id', $domainId)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    /**
     * BE #41: Verify tenant custom domain ownership via real DNS TXT record lookup.
     * POST /api/v1/super-admin/tenants/{id}/domains/{domainId}/verify-dns
     */
    public function verifyDomain(Request $request, string $id, int $domainId): JsonResponse
    {
        $tenant = $this->resolveTenant($id);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Tenant not found.'], 404);
        }

        $tid = (int) $tenant->id;
        $row = DB::table('tenant_domains')
            ->where('id', $domainId)
            ->where('tenant_id', $tid)
            ->first();

        if (! $row) {
            return response()->json(['success' => false, 'message' => 'Domain not found.'], 404);
        }

        $matched = app(TenantDomainVerifier::class)->matches($row->domain, (string) $row->verification_token);

        if ($matched) {
            DB::table('tenant_domains')
                ->where('id', $domainId)
                ->where('tenant_id', $tid)
                ->update([
                    'is_verified' => true,
                    'ssl_status' => DB::raw("CASE WHEN ssl_status = 'active' THEN 'active' ELSE 'provisioning' END"),
                    'verified_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        $actor = $request->user();
        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.domain_dns_verified',
            'domains',
            $request->ip(),
            ['tenant_id' => $tid, 'domain_id' => $domainId, 'domain' => $row->domain, 'verified' => $matched],
            $tid
        );

        return response()->json([
            'success' => $matched,
            'verified' => $matched,
            'message' => $matched ? 'DNS ownership verified.' : 'Public DNS address and ownership verification failed.',
            'data' => DB::table('tenant_domains')->where('id', $domainId)->where('tenant_id', $tid)->first(),
        ], $matched ? 200 : 422);
    }

    /**
     * BE #41: Delete a tenant custom domain mapping.
     * DELETE /api/v1/super-admin/tenants/{id}/domains/{domainId}
     */
    public function destroyDomain(Request $request, string $id, int $domainId): JsonResponse
    {
        $tenant = $this->resolveTenant($id);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Tenant not found.'], 404);
        }

        $tid = (int) $tenant->id;
        $row = DB::table('tenant_domains')
            ->where('id', $domainId)
            ->where('tenant_id', $tid)
            ->first();

        if (! $row) {
            return response()->json(['success' => false, 'message' => 'Domain not found.'], 404);
        }

        DB::table('tenant_domains')->where('id', $domainId)->where('tenant_id', $tid)->delete();

        $actor = $request->user();
        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.domain_deleted',
            'domains',
            $request->ip(),
            ['tenant_id' => $tid, 'domain_id' => $domainId, 'domain' => $row->domain],
            $tid
        );

        return response()->json([
            'success' => true,
            'message' => 'Domain removed.',
        ]);
    }
}
