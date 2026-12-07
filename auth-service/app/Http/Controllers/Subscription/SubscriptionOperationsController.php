<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 3 & 4 - CSV Import, FX, Ledger/KHQR, HRM Sync, Webhooks, Notice & Quota
 */

namespace App\Http\Controllers\Subscription;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Http\Middleware\SubscriptionQuotaMiddleware;
use App\Models\Organization\Tenant;
use App\Models\Subscription\SaasSubscription;
use App\Services\Subscription\CatalogMatcherService;
use App\Services\Subscription\RenewalDateEngine;
use App\Services\UserAuthorizationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SubscriptionOperationsController extends Controller
{
    public function __construct(
        protected RenewalDateEngine $renewalEngine,
        protected CatalogMatcherService $catalogMatcher
    ) {}

    /**
     * Import subscriptions from CSV rows with duplicate detection.
     * POST /api/v1/subscriptions/import/csv
     */
    public function importCsv(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $validated = $request->validate([
            'file_name' => ['nullable', 'string', 'max:255'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.name' => ['required', 'string', 'max:160'],
            'rows.*.amount' => ['required', 'numeric', 'min:0'],
            'rows.*.currency' => ['nullable', 'string', 'size:3'],
            'rows.*.billing_interval' => ['nullable', 'in:weekly,monthly,quarterly,annual'],
            'rows.*.category' => ['nullable', 'string', 'max:80'],
            'rows.*.vendor_domain' => ['nullable', 'string', 'max:190'],
            'rows.*.start_date' => ['nullable', 'date'],
        ]);

        $importedIds = [];
        $skipped = 0;

        $quotaExceeded = false;

        DB::transaction(function () use ($tenantId, $validated, $request, &$importedIds, &$skipped, &$quotaExceeded) {
            $newRows = [];
            $seenInBatch = [];
            foreach ($validated['rows'] as $row) {
                $batchKey = strtolower(trim($row['name'])).'|'.(string) $row['amount'];
                if (isset($seenInBatch[$batchKey])) {
                    $skipped++;

                    continue;
                }

                $exists = SaasSubscription::query()
                    ->forTenant($tenantId)
                    ->whereRaw('LOWER(name) = ?', [strtolower(trim($row['name']))])
                    ->where('amount', $row['amount'])
                    ->exists();

                if ($exists) {
                    $skipped++;

                    continue;
                }
                $seenInBatch[$batchKey] = true;
                $newRows[] = $row;
            }

            if (count($newRows) > 0 && SubscriptionQuotaMiddleware::exceedsFreeQuota($tenantId, count($newRows))) {
                $quotaExceeded = true;

                return;
            }

            foreach ($newRows as $row) {
                $matched = $this->catalogMatcher->match($row['name'], $row['vendor_domain'] ?? null);
                $start = Carbon::parse($row['start_date'] ?? now()->toDateString())->startOfDay();
                $interval = $row['billing_interval'] ?? 'monthly';
                $nextRenewal = $this->renewalEngine->nextUpcomingDate($start, $interval, $start->day);

                $sub = SaasSubscription::create([
                    'tenant_id' => $tenantId,
                    'catalog_id' => $matched['catalog_id'],
                    'name' => trim($row['name']),
                    'vendor_domain' => $matched['vendor_domain'],
                    'logo_url' => $matched['logo_url'],
                    'category' => $row['category'] ?? $matched['category'] ?? 'Productivity',
                    'amount' => $row['amount'],
                    'currency' => strtoupper($row['currency'] ?? 'USD'),
                    'billing_interval' => $interval,
                    'billing_anchor_day' => $start->day,
                    'start_date' => $start->toDateString(),
                    'next_renewal_date' => $nextRenewal->toDateString(),
                    'status' => 'active',
                    'created_by' => $request->user()?->id,
                ]);

                $importedIds[] = $sub->id;
            }
        });

        if ($quotaExceeded) {
            return response()->json([
                'success' => false,
                'code' => 'SUBSCRIPTION_QUOTA_REACHED',
                'message' => 'CSV import exceeds the Free Forever 5-subscription limit. Upgrade to Pro or Enterprise for unlimited tracking.',
                'limit' => SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT,
            ], 402);
        }

        $batchUuid = (string) Str::uuid();
        DB::table('saas_subscription_import_batches')->insert([
            'uuid' => $batchUuid,
            'tenant_id' => $tenantId,
            'file_name' => $validated['file_name'] ?? 'statement-import.csv',
            'imported_count' => count($importedIds),
            'skipped_duplicate_count' => $skipped,
            'status' => 'completed',
            'imported_subscription_ids' => json_encode($importedIds),
            'created_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'CSV statement import completed.',
            'data' => [
                'batch_uuid' => $batchUuid,
                'imported_count' => count($importedIds),
                'skipped_duplicate_count' => $skipped,
            ],
        ], 201);
    }

    /**
     * List CSV import batches for rollback control.
     * GET /api/v1/subscriptions/import/batches
     */
    public function importBatches(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $batches = DB::table('saas_subscription_import_batches')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        return response()->json(['success' => true, 'data' => $batches]);
    }

    /**
     * Roll back a CSV import batch.
     * POST /api/v1/subscriptions/import/{batchUuid}/rollback
     */
    public function rollbackImport(Request $request, string $batchUuid)
    {
        $tenantId = $this->requireTenantId($request);
        $batch = DB::table('saas_subscription_import_batches')
            ->where('tenant_id', $tenantId)
            ->where('uuid', $batchUuid)
            ->first();

        if (! $batch || $batch->status === 'rolled_back') {
            return response()->json(['success' => false, 'message' => 'Import batch not found or already rolled back.'], 404);
        }

        $ids = json_decode((string) $batch->imported_subscription_ids, true) ?: [];
        if (! empty($ids)) {
            SaasSubscription::query()->forTenant((int) $tenantId)->whereIn('id', $ids)->delete();
        }

        DB::table('saas_subscription_import_batches')
            ->where('id', $batch->id)
            ->update(['status' => 'rolled_back', 'updated_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Import batch rolled back cleanly.']);
    }

    /**
     * Get cached FX rates (with daily DB snapshot).
     * GET /api/v1/subscriptions/exchange-rates
     */
    public function exchangeRates(Request $request)
    {
        $rates = Cache::remember('saas_sub:fx_rates:USD', 3600, function () {
            $today = Carbon::today()->toDateString();
            $rows = DB::table('currency_exchange_rates')
                ->where('base_currency', 'USD')
                ->orderByDesc('effective_date')
                ->get()
                ->unique('target_currency');

            if ($rows->isEmpty()) {
                $defaults = [
                    ['target_currency' => 'USD', 'rate' => 1.000000],
                    ['target_currency' => 'KHR', 'rate' => 4100.000000],
                    ['target_currency' => 'EUR', 'rate' => 0.920000],
                    ['target_currency' => 'SGD', 'rate' => 1.340000],
                ];
                foreach ($defaults as $d) {
                    DB::table('currency_exchange_rates')->updateOrInsert(
                        ['base_currency' => 'USD', 'target_currency' => $d['target_currency'], 'effective_date' => $today],
                        ['rate' => $d['rate'], 'source' => 'nbc_reference', 'created_at' => now(), 'updated_at' => now()]
                    );
                }

                return $defaults;
            }

            return $rows->map(fn ($r) => [
                'target_currency' => $r->target_currency,
                'rate' => (float) $r->rate,
                'effective_date' => $r->effective_date,
            ])->values()->all();
        });

        return response()->json(['success' => true, 'base' => 'USD', 'data' => $rates]);
    }

    /**
     * Sync or update currency exchange rate snapshot (Platform Super Admin only).
     * POST /api/v1/subscriptions/exchange-rates/sync
     */
    public function syncExchangeRates(Request $request)
    {
        $actor = $request->user();
        if (! $actor || ! UserAuthorizationService::hasPlatformSuperAdminRole($actor)) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'code' => 'FORBIDDEN',
                'message' => 'Platform super admin authorization is required to update shared exchange rates.',
            ], 403);
        }

        $validated = $request->validate([
            'target_currency' => ['required', 'string', 'size:3'],
            'rate' => ['required', 'numeric', 'min:0.0001'],
        ]);

        $targetCurrency = strtoupper($validated['target_currency']);
        $today = Carbon::today()->toDateString();

        $existing = DB::table('currency_exchange_rates')
            ->where('base_currency', 'USD')
            ->where('target_currency', $targetCurrency)
            ->orderByDesc('effective_date')
            ->first();
        $oldRate = $existing ? (float) $existing->rate : null;

        DB::table('currency_exchange_rates')->updateOrInsert(
            [
                'base_currency' => 'USD',
                'target_currency' => $targetCurrency,
                'effective_date' => $today,
            ],
            [
                'rate' => $validated['rate'],
                'source' => 'manual_sync',
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
        Cache::forget('saas_sub:fx_rates:USD');

        if (class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $actor->id,
                $actor->name ?? $actor->email ?? 'super_admin',
                'subscription.exchange_rate_updated',
                'subscriptions',
                $request->ip(),
                [
                    'base_currency' => 'USD',
                    'target_currency' => $targetCurrency,
                    'effective_date' => $today,
                    'old_rate' => $oldRate,
                    'new_rate' => (float) $validated['rate'],
                    'request_id' => $request->attributes->get('request_id') ?? $request->header('X-Request-ID'),
                ]
            );
        }

        return $this->exchangeRates($request);
    }

    /**
     * Sync a confirmed subscription renewal payment into the Finance Ledger.
     * POST /api/v1/subscriptions/{id}/ledger-sync
     */
    public function syncToLedger(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $sub = $this->findSub($tenantId, $id);
        if (! $sub) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $validated = $request->validate([
            'payment_method' => ['nullable', 'string', 'max:60'],
            'reference_no' => ['nullable', 'string', 'max:120'],
        ]);

        $uuid = (string) Str::uuid();
        DB::table('saas_subscription_ledger_syncs')->insert([
            'uuid' => $uuid,
            'tenant_id' => $tenantId,
            'saas_subscription_id' => $sub->id,
            'amount' => $sub->amount,
            'currency' => $sub->currency,
            'payment_method' => $validated['payment_method'] ?? ($sub->payment_method ?: 'corporate_card'),
            'reference_no' => $validated['reference_no'] ?? 'GL-'.strtoupper(Str::random(8)),
            'status' => 'synced',
            'synced_at' => now(),
            'synced_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Subscription renewal synced to General Ledger.',
            'data' => ['sync_uuid' => $uuid, 'amount' => $sub->amount, 'currency' => $sub->currency],
        ], 201);
    }

    /**
     * Verify & match a Bakong KHQR vendor payment for a SaaS subscription.
     * POST /api/v1/subscriptions/payments/khqr-match
     */
    public function matchKhqrPayment(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $validated = $request->validate([
            'subscription_id' => ['required', 'string'],
            'khqr_md5' => ['required', 'string', 'max:120'],
            'paid_amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['required', 'in:USD,KHR'],
        ]);

        $sub = $this->findSub($tenantId, $validated['subscription_id']);
        if (! $sub) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $duplicate = DB::table('saas_subscription_ledger_syncs')
            ->where('tenant_id', $tenantId)
            ->where('khqr_md5', $validated['khqr_md5'])
            ->exists();
        if ($duplicate) {
            return response()->json([
                'success' => false,
                'code' => 'DUPLICATE_KHQR_REFERENCE',
                'message' => 'This KHQR reference has already been recorded.',
            ], 409);
        }

        $uuid = (string) Str::uuid();
        DB::table('saas_subscription_ledger_syncs')->insert([
            'uuid' => $uuid,
            'tenant_id' => $tenantId,
            'saas_subscription_id' => $sub->id,
            'amount' => $validated['paid_amount'],
            'currency' => $validated['currency'],
            'payment_method' => 'bakong_khqr',
            'reference_no' => 'KHQR-'.substr($validated['khqr_md5'], 0, 10),
            'khqr_md5' => $validated['khqr_md5'],
            'status' => 'pending_verification',
            'synced_at' => now(),
            'synced_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Bakong KHQR reference recorded and pending provider verification.',
            'data' => ['sync_uuid' => $uuid, 'khqr_md5' => $validated['khqr_md5'], 'status' => 'pending_verification'],
        ], 201);
    }

    /**
     * List recent ledger & KHQR syncs.
     * GET /api/v1/subscriptions/ledger-syncs
     */
    public function ledgerSyncs(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $rows = DB::table('saas_subscription_ledger_syncs as l')
            ->join('saas_subscriptions as s', 'l.saas_subscription_id', '=', 's.id')
            ->where('l.tenant_id', $tenantId)
            ->orderByDesc('l.synced_at')
            ->select('l.*', 's.name as subscription_name')
            ->limit(30)
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /**
     * List assigned seats & HRM de-provisioning status.
     * GET /api/v1/subscriptions/{id}/members
     */
    public function listMembers(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $sub = $this->findSub($tenantId, $id);
        if (! $sub) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $members = DB::table('saas_subscription_members')
            ->where('tenant_id', $tenantId)
            ->where('saas_subscription_id', $sub->id)
            ->orderBy('seat_status')
            ->get();

        return response()->json(['success' => true, 'data' => $members]);
    }

    /**
     * Sync members against HRM employees table and auto-flag offboarded staff as orphaned.
     * POST /api/v1/subscriptions/{id}/members/sync
     */
    public function syncMembers(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $sub = $this->findSub($tenantId, $id);
        if (! $sub) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $validated = $request->validate([
            'members' => ['nullable', 'array'],
            'members.*.member_name' => ['required_with:members', 'string', 'max:160'],
            'members.*.member_email' => ['required_with:members', 'email', 'max:190'],
            'members.*.employee_id' => ['nullable', 'integer'],
        ]);

        if (! empty($validated['members'])) {
            foreach ($validated['members'] as $m) {
                DB::table('saas_subscription_members')->updateOrInsert(
                    [
                        'tenant_id' => $tenantId,
                        'saas_subscription_id' => $sub->id,
                        'member_email' => strtolower($m['member_email']),
                    ],
                    [
                        'employee_id' => $m['employee_id'] ?? null,
                        'member_name' => $m['member_name'],
                        'seat_status' => 'active',
                        'last_active_at' => now(),
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }
        }

        // Cross-check HRM employees table for inactive/terminated staff
        $orphanedCount = 0;
        if (DB::getSchemaBuilder()->hasTable('employees')) {
            $inactiveIds = DB::table('employees')
                ->where('tenant_id', $tenantId)
                ->whereIn('status', ['terminated', 'resigned', 'inactive'])
                ->pluck('id')
                ->all();

            if (! empty($inactiveIds)) {
                $orphanedCount = DB::table('saas_subscription_members')
                    ->where('tenant_id', $tenantId)
                    ->where('saas_subscription_id', $sub->id)
                    ->whereIn('employee_id', $inactiveIds)
                    ->where('seat_status', 'active')
                    ->update(['seat_status' => 'orphaned', 'updated_at' => now()]);
            }
        }

        $members = DB::table('saas_subscription_members')
            ->where('tenant_id', $tenantId)
            ->where('saas_subscription_id', $sub->id)
            ->get();

        return response()->json([
            'success' => true,
            'orphaned_flagged' => $orphanedCount,
            'data' => $members,
        ]);
    }

    /**
     * Reclaim an orphaned or inactive license seat.
     * POST /api/v1/subscriptions/{id}/members/{memberId}/reclaim
     */
    public function reclaimMember(Request $request, string $id, int $memberId)
    {
        $tenantId = $this->requireTenantId($request);
        $sub = $this->findSub($tenantId, $id);
        if (! $sub) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        DB::table('saas_subscription_members')
            ->where('tenant_id', $tenantId)
            ->where('saas_subscription_id', $sub->id)
            ->where('id', $memberId)
            ->update(['seat_status' => 'reclaimed', 'updated_at' => now()]);

        if ($sub->seats_assigned > 0) {
            $sub->decrement('seats_assigned');
        }

        return response()->json(['success' => true, 'message' => 'License seat reclaimed.']);
    }

    /**
     * List outbound webhooks.
     * GET /api/v1/subscriptions/webhooks
     */
    public function listWebhooks(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $hooks = DB::table('saas_subscription_webhooks')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($w) {
                return [
                    'id' => $w->id,
                    'uuid' => $w->uuid,
                    'tenant_id' => $w->tenant_id,
                    'name' => $w->name,
                    'channel' => $w->channel,
                    'endpoint_url' => $this->maskWebhookUrl((string) $w->endpoint_url),
                    'events' => json_decode((string) $w->events, true) ?: [],
                    'is_active' => (bool) $w->is_active,
                    'has_secret' => ! empty($w->secret_key),
                    'created_at' => $w->created_at,
                    'updated_at' => $w->updated_at,
                ];
            });

        return response()->json(['success' => true, 'data' => $hooks]);
    }

    /**
     * Register an outbound webhook (Telegram, Slack, Zapier, Custom).
     * POST /api/v1/subscriptions/webhooks
     */
    public function storeWebhook(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'channel' => ['required', 'in:telegram,slack,zapier,custom'],
            'endpoint_url' => ['required', 'url', 'max:500'],
            'events' => ['nullable', 'array'],
        ]);

        if (! $this->isSafeOutboundWebhookUrl($validated['endpoint_url'])) {
            return response()->json([
                'success' => false,
                'code' => 'UNSAFE_WEBHOOK_URL',
                'message' => 'Webhook endpoint URL must use HTTPS and point to a public, non-internal destination.',
            ], 422);
        }

        $uuid = (string) Str::uuid();
        $secret = 'whsec_'.Str::random(24);
        DB::table('saas_subscription_webhooks')->insert([
            'uuid' => $uuid,
            'tenant_id' => $tenantId,
            'name' => $validated['name'],
            'channel' => $validated['channel'],
            'endpoint_url' => $validated['endpoint_url'],
            'secret_key' => Crypt::encryptString($secret),
            'events' => json_encode($validated['events'] ?? ['renewal.upcoming', 'budget.warning']),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (class_exists(AuditLogController::class) && $request->user()) {
            AuditLogController::log(
                $request->user()->id,
                $request->user()->name ?? $request->user()->email ?? 'user',
                'subscription.webhook_created',
                'subscriptions',
                $request->ip(),
                ['webhook_uuid' => $uuid, 'channel' => $validated['channel'], 'tenant_id' => $tenantId]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Webhook endpoint registered.',
            'data' => ['uuid' => $uuid, 'has_secret' => true],
        ], 201);
    }

    private function maskWebhookUrl(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return '***';
        }
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'];
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}/***";
    }

    private function isSafeOutboundWebhookUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        $resolvedIps = @gethostbynamel($host);
        if (is_array($resolvedIps) && $resolvedIps !== []) {
            foreach ($resolvedIps as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Delete an outbound webhook.
     * DELETE /api/v1/subscriptions/webhooks/{webhookUuid}
     */
    public function deleteWebhook(Request $request, string $webhookUuid)
    {
        $tenantId = $this->requireTenantId($request);
        DB::table('saas_subscription_webhooks')
            ->where('tenant_id', $tenantId)
            ->where('uuid', $webhookUuid)
            ->delete();

        return response()->json(['success' => true, 'message' => 'Webhook removed.']);
    }

    /**
     * List contract notice milestones.
     * GET /api/v1/subscriptions/{id}/notice-milestones
     */
    public function listNoticeMilestones(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $sub = $this->findSub($tenantId, $id);
        if (! $sub) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $rows = DB::table('saas_subscription_notice_milestones')
            ->where('tenant_id', $tenantId)
            ->where('saas_subscription_id', $sub->id)
            ->orderBy('opt_out_deadline')
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /**
     * Create a contract renewal notice milestone.
     * POST /api/v1/subscriptions/{id}/notice-milestones
     */
    public function storeNoticeMilestone(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $sub = $this->findSub($tenantId, $id);
        if (! $sub) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $validated = $request->validate([
            'notice_days_before' => ['required', 'integer', 'min:1', 'max:180'],
            'auto_renew_locked' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $deadline = Carbon::parse($sub->next_renewal_date)
            ->subDays((int) $validated['notice_days_before'])
            ->toDateString();

        $milestoneId = DB::table('saas_subscription_notice_milestones')->insertGetId([
            'tenant_id' => $tenantId,
            'saas_subscription_id' => $sub->id,
            'notice_days_before' => $validated['notice_days_before'],
            'opt_out_deadline' => $deadline,
            'auto_renew_locked' => (bool) ($validated['auto_renew_locked'] ?? true),
            'status' => 'upcoming',
            'notes' => $validated['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Notice milestone scheduled.',
            'data' => DB::table('saas_subscription_notice_milestones')->find($milestoneId),
        ], 201);
    }

    /**
     * Return tenant freemium quota & plan comparison status.
     * GET /api/v1/subscriptions/quota-status
     */
    public function quotaStatus(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find($tenantId);
        $tier = $tenant?->client_tier ?? 'free_personal';
        $activeCount = SaasSubscription::query()
            ->forTenant($tenantId)
            ->whereIn('status', ['active', 'trial'])
            ->count();

        $limit = $tier === 'free_personal' ? SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT : null;

        return response()->json([
            'success' => true,
            'data' => [
                'client_tier' => $tier,
                'is_free_forever' => $tier === 'free_personal',
                'active_count' => $activeCount,
                'limit' => $limit,
                'remaining' => $limit !== null ? max(0, $limit - $activeCount) : null,
            ],
        ]);
    }

    protected function requireTenantId(Request $request): ?int
    {
        $tenantId = $this->getTenantId($request);
        if (empty($tenantId) || $tenantId === 'all') {
            $tenantId = $request->user()?->tenant_id;
        }

        return $tenantId ? (int) $tenantId : null;
    }

    protected function findSub(?int $tenantId, string $identifier): ?SaasSubscription
    {
        if (! $tenantId) {
            return null;
        }

        return SaasSubscription::query()
            ->forTenant($tenantId)
            ->where(fn ($q) => ctype_digit($identifier) ? $q->where('id', (int) $identifier) : $q->where('uuid', $identifier))
            ->first();
    }
}
