<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Http\Requests\Billing\CancelSubscriptionRequest;
use App\Http\Requests\Billing\ReviewRefundRequest;
use App\Http\Requests\Billing\StoreRefundRequest;
use App\Http\Requests\Billing\SuperAdminCancelSubscriptionRequest;
use App\Http\Resources\Billing\SubscriptionCancellationResource;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\SubscriptionBillingEvent;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Billing\SubscriptionPaymentWebhookEvent;
use App\Models\Organization\Tenant;
use App\Models\System\PlatformDeliveryLog;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Services\ModuleEntitlementService;
use App\Services\PasskeyService;
use App\Services\UserAuthorizationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PlatformBillingController extends Controller
{
    public function __construct(
        protected PlatformSubscriptionPaymentService $billingService
    ) {}

    /**
     * List active platform payment providers available for tenant checkout (public metadata only).
     * GET /api/v1/billing/providers
     */
    public function listTenantProviders(): JsonResponse
    {
        $providers = PaymentProviderAccount::where('is_active', true)
            ->orderByDesc('id')
            ->get()
            ->filter(fn (PaymentProviderAccount $account) => $this->billingService->allowsProvider($account))
            ->map(fn (PaymentProviderAccount $account) => [
                'id' => (int) $account->id,
                'uuid' => (string) $account->uuid,
                'name' => (string) $account->name,
                'provider' => (string) $account->provider,
                'environment' => (string) $account->environment,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => $providers,
        ]);
    }

    /**
     * View current subscriptions, live tenant usage and the latest subscription's billing history.
     * GET /api/v1/billing/subscription
     */
    public function showSubscription(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);

        $subscription = DB::table('tenant_subscriptions')
            ->where('tenant_id', (int) $tenantId)
            ->orderByDesc('id')
            ->first();

        $paymentRelations = ['tenantSubscription:id,plan_name,billing_cycle', 'providerAccount:id,name,provider'];
        if (Schema::hasTable('subscription_payment_items')) {
            $paymentRelations[] = 'items';
        }

        $payments = $subscription
            ? SubscriptionPayment::with($paymentRelations)
                ->where('tenant_subscription_id', $subscription->id)
                ->orderByDesc('id')
                ->limit(25)
                ->get()
            : collect();

        $events = $subscription
            ? SubscriptionBillingEvent::where('tenant_subscription_id', $subscription->id)
                ->orderByDesc('id')
                ->limit(25)
                ->get()
            : collect();

        $outletsUsed = Schema::hasTable('outlets')
            ? (int) DB::table('outlets')->where('tenant_id', (int) $tenantId)->count()
            : 0;
        $staffUsed = 0;
        if (Schema::hasTable('tenant_users')) {
            $staffUsed = (int) DB::table('tenant_users')
                ->where('tenant_id', (int) $tenantId)
                ->where('status', 'active')
                ->count();
        } elseif (Schema::hasTable('users') && Schema::hasColumn('users', 'tenant_id')) {
            $staffUsed = (int) DB::table('users')
                ->where('tenant_id', (int) $tenantId)
                ->where('is_active', true)
                ->count();
        }
        $enabledModulesCount = Schema::hasTable('tenant_modules')
            ? (int) DB::table('tenant_modules')->where('tenant_id', (int) $tenantId)->where('is_active', true)->count()
            : 0;

        $effectiveSubscription = DB::table('tenant_subscriptions')
            ->where('tenant_id', (int) $tenantId)
            ->whereIn('status', ['active', 'past_due'])
            ->orderByDesc('id')
            ->first();

        $registersUsed = Schema::hasTable('outlets') && Schema::hasColumn('outlets', 'registers_count')
            ? (int) DB::table('outlets')->where('tenant_id', (int) $tenantId)->sum('registers_count')
            : 0;

        $usage = [
            'outlets_used' => $outletsUsed,
            'max_outlets' => (int) ($tenant?->max_outlets ?? $effectiveSubscription?->max_outlets ?? 1),
            'staff_used' => $staffUsed,
            'max_staff' => (int) ($tenant?->max_users ?? $effectiveSubscription?->max_users ?? 5),
            'registers_used' => $registersUsed,
            'max_registers' => (int) ($tenant?->max_registers ?? $effectiveSubscription?->max_registers ?? 2),
            'enabled_modules_count' => $enabledModulesCount,
        ];

        $pendingLimits = ($subscription && ($subscription->status ?? null) === 'pending')
            ? [
                'max_outlets' => (int) ($subscription->max_outlets ?? $usage['max_outlets']),
                'max_staff' => (int) ($subscription->max_users ?? $usage['max_staff']),
                'max_registers' => (int) ($subscription->max_registers ?? $usage['max_registers']),
            ]
            : null;

        $subscriptions = $this->currentSubscriptions((int) $tenantId);

        if ($subscription) {
            $subscription = $this->attachAvailableActions($subscription);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'subscription' => $subscription,
                'subscriptions' => $subscriptions,
                'module_access' => $this->moduleAccessMatrix((int) $tenantId, $subscriptions),
                'payments' => $payments,
                'billing_events' => $events,
                'usage' => $usage,
                'pending_limits' => $pendingLimits,
            ],
        ]);
    }

    /**
     * Staff-accessible module entitlement matrix without financial/payment history.
     * GET /api/v1/billing/entitlements
     */
    public function showEntitlements(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $subscriptions = $this->currentSubscriptions((int) $tenantId);

        return response()->json([
            'success' => true,
            'data' => [
                'module_access' => $this->moduleAccessMatrix((int) $tenantId, $subscriptions),
            ],
        ]);
    }

    private function currentSubscriptions(int $tenantId): array
    {
        $selectColumns = [
            'id', 'uuid', 'plan_id', 'plan_name', 'plan_type', 'status', 'billing_cycle',
            'agreed_price', 'currency',
            'starts_at', 'expires_at', 'grace_period_ends_at', 'suspended_at', 'cancelled_at', 'entitlements_json',
        ];
        foreach (['cancel_at_period_end', 'cancel_requested_at', 'cancellation_reason'] as $col) {
            if (Schema::hasColumn('tenant_subscriptions', $col)) {
                $selectColumns[] = $col;
            }
        }

        $subscriptions = DB::table('tenant_subscriptions')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['active', 'past_due', 'pending', 'suspended'])
            ->orderByDesc('id')
            ->get($selectColumns);

        $moduleSubscriptionIds = $subscriptions->where('plan_type', 'module')->pluck('id');
        $entitlements = $moduleSubscriptionIds->isEmpty() ? collect() : DB::table('subscription_entitlements')
            ->whereIn('tenant_subscription_id', $moduleSubscriptionIds)
            ->orderBy('module_id')
            ->get(['tenant_subscription_id', 'module_id'])
            ->groupBy('tenant_subscription_id');

        foreach ($subscriptions as $subscription) {
            // Family coverage is dynamic and has no fixed module assignments.
            $subscription->module_ids = match ($subscription->plan_type) {
                'module' => $entitlements->get($subscription->id, collect())->pluck('module_id')->all(),
                'family' => [],
                default => json_decode((string) $subscription->entitlements_json, true) ?: [],
            };
            unset($subscription->entitlements_json);
            $this->attachAvailableActions($subscription);
        }

        return $subscriptions->all();
    }

    private function attachAvailableActions(object $subscription): object
    {
        $now = now()->utc();
        $status = strtolower((string) ($subscription->status ?? ''));
        $cancelAtEnd = (bool) ($subscription->cancel_at_period_end ?? false);
        $hasFutureExpiry = ! empty($subscription->expires_at)
            && Carbon::parse($subscription->expires_at)->utc()->gt($now);

        $subscription->cancel_at_period_end = $cancelAtEnd;
        $subscription->available_actions = [
            'can_cancel' => $status === 'active' && ! $cancelAtEnd && $hasFutureExpiry,
            'can_resume' => $status === 'active' && $cancelAtEnd && $hasFutureExpiry,
            'can_resubscribe' => in_array($status, ['cancelled', 'expired', 'suspended'], true),
        ];

        return $subscription;
    }

    /**
     * Build a per-module access matrix (Module Plan vs Family Plan) for the billing UI.
     *
     * @param  array<int, object>  $subscriptions
     * @return array<int, array<string, mixed>>
     */
    private function moduleAccessMatrix(int $tenantId, array $subscriptions): array
    {
        if (! Schema::hasTable('platform_modules')) {
            return [];
        }

        $now = now()->utc();
        $enabledModules = app(ModuleEntitlementService::class)->getEnabledModulesForTenant($tenantId);
        $enabledLookup = array_flip($enabledModules);

        $eligibleFamilySub = null;
        $eligibleModuleSubs = [];

        foreach ($subscriptions as $sub) {
            if (! ModuleEntitlementService::isPaidSubscriptionEligible($sub, $now)) {
                continue;
            }
            if (($sub->plan_type ?? null) === 'family' && $eligibleFamilySub === null) {
                $eligibleFamilySub = $sub;
            } elseif (($sub->plan_type ?? null) === 'module') {
                foreach ($sub->module_ids ?? [] as $modId) {
                    $key = strtolower((string) $modId);
                    if (! isset($eligibleModuleSubs[$key])) {
                        $eligibleModuleSubs[$key] = $sub;
                    }
                }
            }
        }

        $paidModules = DB::table('platform_modules')
            ->where('is_active', true)
            ->where('is_core', false)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'category', 'icon', 'href']);

        $matrix = [];
        foreach ($paidModules as $module) {
            $moduleId = strtolower((string) $module->id);
            $isEntitled = isset($enabledLookup[$moduleId]);
            $moduleSub = $eligibleModuleSubs[$moduleId] ?? null;

            if ($isEntitled && $moduleSub !== null) {
                $unlocked = true;
                $source = 'module';
                $status = (string) $moduleSub->status;
                $expiresAt = $moduleSub->expires_at;
                $graceEndsAt = $moduleSub->grace_period_ends_at;
            } elseif ($isEntitled && $eligibleFamilySub !== null) {
                $unlocked = true;
                $source = 'family';
                $status = (string) $eligibleFamilySub->status;
                $expiresAt = $eligibleFamilySub->expires_at;
                $graceEndsAt = $eligibleFamilySub->grace_period_ends_at;
            } elseif ($isEntitled) {
                $unlocked = true;
                $source = 'legacy';
                $status = 'active';
                $expiresAt = null;
                $graceEndsAt = null;
            } else {
                $unlocked = false;
                $source = 'locked';
                $status = 'locked';
                $expiresAt = null;
                $graceEndsAt = null;
            }

            $matrix[] = [
                'module_id' => $moduleId,
                'name' => (string) $module->name,
                'category' => (string) ($module->category ?? ''),
                'unlocked' => $unlocked,
                'access_source' => $source,
                'covered_by_family' => true,
                'status' => $status,
                'expires_at' => $expiresAt,
                'grace_period_ends_at' => $graceEndsAt,
            ];
        }

        return $matrix;
    }

    /**
     * Initiate a CodeBridge plan subscription checkout (pending payment; server sets price & currency).
     * POST /api/v1/billing/checkout
     */
    public function initiateCheckout(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $validated = $request->validate([
            'plan_id' => ['required', 'integer'],
            'provider_account_id' => ['required', 'integer'],
            'promo_code' => ['nullable', 'string', 'max:50'],
            'billing_cycle' => ['nullable', 'in:monthly,annual'],
            'module_id' => ['nullable', 'string', 'max:64'],
            'schedule_after_existing' => ['nullable', 'boolean'],
        ]);

        $tenant = Tenant::find((int) $tenantId);
        $provider = PaymentProviderAccount::where('id', (int) $validated['provider_account_id'])
            ->where('is_active', true)
            ->first();

        if (! $tenant || ! $provider) {
            return response()->json(['success' => false, 'message' => 'Tenant or active payment provider not found.'], 404);
        }

        try {
            $checkout = $this->billingService->initiateCheckout(
                tenant: $tenant,
                planId: (int) $validated['plan_id'],
                providerAccount: $provider,
                actorId: $request->user()?->id,
                promoCode: $validated['promo_code'] ?? null,
                billingCycle: $validated['billing_cycle'] ?? null,
                moduleId: $validated['module_id'] ?? null,
                scheduleAfterExisting: (bool) ($validated['schedule_after_existing'] ?? false)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Checkout initiated. Complete payment with the provider to activate access.',
            'data' => [
                'tenant_subscription_id' => $checkout['tenant_subscription_id'],
                'payment' => $checkout['payment'],
                'change_type' => $checkout['change_type'] ?? null,
                'proration_credit' => $checkout['proration_credit'] ?? 0.0,
                'scheduled_starts_at' => $checkout['scheduled_starts_at'] ?? null,
            ],
        ], 201);
    }

    /**
     * Schedule an active subscription for cancellation at the end of its paid billing period.
     * POST /api/v1/billing/subscriptions/{uuid}/cancel
     */
    public function cancelSubscription(CancelSubscriptionRequest $request, string $uuid): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Organization not found.'], 404);
        }

        $validated = $request->validated();

        try {
            $result = $this->billingService->scheduleCancellation(
                tenant: $tenant,
                subscriptionUuid: $uuid,
                reason: (string) $validated['reason'],
                feedback: $validated['feedback'] ?? null,
                actorId: $request->user()?->id,
                ip: $request->ip(),
                requestRefund: (bool) ($validated['request_refund'] ?? false)
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $payload = (new SubscriptionCancellationResource($result['subscription']))->resolve($request);
        if (! empty($result['refund_request'])) {
            $rr = $result['refund_request'];
            $payload['refund_request'] = [
                'uuid' => $rr->uuid,
                'refund_reference' => $rr->refund_reference,
                'status' => $rr->status,
                'refund_type' => $rr->refund_type,
                'original_amount' => (float) ($rr->original_amount ?? 0),
                'requested_amount' => (float) $rr->requested_amount,
                'currency' => $rr->currency,
            ];
        }

        return response()->json([
            'success' => true,
            'message' => $result['already_scheduled']
                ? 'Subscription cancellation is already scheduled.'
                : (! empty($result['refund_request'])
                    ? 'Subscription cancellation scheduled and refund request submitted for review.'
                    : 'Subscription cancellation scheduled.'),
            'data' => $payload,
        ]);
    }

    /**
     * Server-side refund preview for a tenant subscription.
     * GET /api/v1/billing/subscriptions/{uuid}/refund-preview
     */
    public function refundPreview(Request $request, string $uuid): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Organization not found.'], 404);
        }

        try {
            $preview = $this->billingService->previewRefundForSubscription($tenant, $uuid);
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        }

        unset($preview['payment_id']);

        return response()->json(['success' => true, 'data' => $preview]);
    }

    /**
     * Organization billing summary grouped by currency (pending refunds do not reduce net_paid).
     * GET /api/v1/billing/summary
     */
    public function billingSummary(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $payments = DB::table('subscription_payments as p')
            ->join('tenant_subscriptions as s', 's.id', '=', 'p.tenant_subscription_id')
            ->where('s.tenant_id', (int) $tenantId)
            ->whereIn('p.status', ['paid', 'refunded'])
            ->get([
                'p.status',
                'p.expected_amount',
                'p.paid_amount',
                'p.expected_currency',
                'p.paid_currency',
            ]);

        $byCurrency = [];
        foreach ($payments as $p) {
            $cur = strtoupper((string) ($p->paid_currency ?: $p->expected_currency ?: 'USD'));
            if (! isset($byCurrency[$cur])) {
                $byCurrency[$cur] = ['currency' => $cur, 'total_paid' => 0.0, 'total_refunded' => 0.0, 'refund_pending' => 0.0, 'net_paid' => 0.0];
            }
            $amt = (float) ($p->paid_amount ?? $p->expected_amount ?? 0);
            $byCurrency[$cur]['total_paid'] += $amt;
        }

        if (Schema::hasTable('subscription_refund_requests')) {
            $refunds = DB::table('subscription_refund_requests')
                ->where('tenant_id', (int) $tenantId)
                ->whereIn('status', ['pending', 'approved', 'processing', 'reconciling', 'completed'])
                ->get(['status', 'requested_amount', 'approved_amount', 'refunded_amount', 'currency']);

            foreach ($refunds as $r) {
                $cur = strtoupper((string) ($r->currency ?: 'USD'));
                if (! isset($byCurrency[$cur])) {
                    $byCurrency[$cur] = ['currency' => $cur, 'total_paid' => 0.0, 'total_refunded' => 0.0, 'refund_pending' => 0.0, 'net_paid' => 0.0];
                }
                if (in_array($r->status, ['approved', 'completed'], true)) {
                    $byCurrency[$cur]['total_refunded'] += (float) ($r->refunded_amount > 0 ? $r->refunded_amount : ($r->approved_amount ?? $r->requested_amount));
                } else {
                    $byCurrency[$cur]['refund_pending'] += (float) ($r->requested_amount ?? 0);
                }
            }
        }

        foreach ($byCurrency as $cur => $row) {
            $byCurrency[$cur]['total_paid'] = round($row['total_paid'], 2);
            $byCurrency[$cur]['total_refunded'] = round($row['total_refunded'], 2);
            $byCurrency[$cur]['refund_pending'] = round($row['refund_pending'], 2);
            $byCurrency[$cur]['net_paid'] = round(max(0.0, $row['total_paid'] - $row['total_refunded']), 2);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'currencies' => array_values($byCurrency),
                'primary' => $byCurrency['USD'] ?? (array_values($byCurrency)[0] ?? [
                    'currency' => 'USD',
                    'total_paid' => 0.0,
                    'total_refunded' => 0.0,
                    'refund_pending' => 0.0,
                    'net_paid' => 0.0,
                ]),
            ],
        ]);
    }

    /**
     * Complete paginated organization billing history across ALL historical subscriptions.
     * GET /api/v1/billing/history
     */
    public function billingHistory(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $q = trim((string) $request->query('q', ''));
        $paymentStatus = strtolower(trim((string) $request->query('payment_status', '')));
        $refundStatus = strtolower(trim((string) $request->query('refund_status', '')));
        $fromDate = trim((string) $request->query('from', ''));
        $toDate = trim((string) $request->query('to', ''));
        $perPage = min(100, max(1, (int) $request->query('per_page', 25)));

        $query = DB::table('subscription_payments as p')
            ->join('tenant_subscriptions as s', 's.id', '=', 'p.tenant_subscription_id')
            ->leftJoin('payment_provider_accounts as ppa', 'ppa.id', '=', 'p.provider_account_id')
            ->where('s.tenant_id', (int) $tenantId)
            ->orderByDesc('p.id');

        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
            $query->where(function ($sub) use ($like) {
                $sub->where('p.merchant_reference', 'like', $like)
                    ->orWhere('p.tran_id', 'like', $like)
                    ->orWhere('s.plan_name', 'like', $like);
            });
        }

        if ($paymentStatus !== '' && $paymentStatus !== 'all') {
            $query->where('p.status', $paymentStatus);
        }

        if ($fromDate !== '') {
            $query->whereDate('p.created_at', '>=', $fromDate);
        }
        if ($toDate !== '') {
            $query->whereDate('p.created_at', '<=', $toDate);
        }

        $paginator = $query->select([
            'p.id',
            'p.uuid',
            'p.merchant_reference',
            'p.tran_id',
            'p.expected_amount',
            'p.paid_amount',
            'p.expected_currency',
            'p.paid_currency',
            'p.status as payment_status',
            'p.paid_at',
            'p.verified_at',
            'p.created_at',
            's.id as subscription_id',
            's.uuid as subscription_uuid',
            's.plan_name',
            's.plan_type',
            's.billing_cycle',
            's.status as subscription_status',
            's.discount_amount',
            's.starts_at as service_starts_at',
            's.expires_at as service_ends_at',
            'ppa.name as provider_name',
            'ppa.provider as provider_code',
        ])->paginate($perPage);

        $paymentIds = collect($paginator->items())->pluck('id')->all();
        $refundsByPayment = collect();
        if (! empty($paymentIds) && Schema::hasTable('subscription_refund_requests')) {
            $refundsByPayment = DB::table('subscription_refund_requests')
                ->whereIn('subscription_payment_id', $paymentIds)
                ->orderByDesc('id')
                ->get([
                    'id', 'uuid', 'refund_reference', 'subscription_payment_id',
                    'status', 'refund_type', 'requested_amount', 'approved_amount', 'refunded_amount',
                ])
                ->groupBy('subscription_payment_id');
        }

        $items = collect($paginator->items())->map(function ($row) use ($refundsByPayment) {
            $refs = $refundsByPayment->get($row->id, collect());
            $latest = $refs->first();
            $refundedTotal = (float) $refs
                ->whereIn('status', ['approved', 'completed'])
                ->sum(fn ($r) => (float) ($r->refunded_amount > 0 ? $r->refunded_amount : ($r->approved_amount ?? $r->requested_amount)));
            $paid = (float) ($row->paid_amount ?? $row->expected_amount ?? 0);

            $row->refund_status = $latest?->status ?? null;
            $row->refund_reference = $latest?->refund_reference ?? null;
            $row->refunded_amount = round($refundedTotal, 2);
            $row->remaining_refundable_amount = round(max(0.0, $paid - $refundedTotal), 2);

            return $row;
        });

        if ($refundStatus !== '' && $refundStatus !== 'all') {
            $items = $items->filter(fn ($row) => strtolower((string) ($row->refund_status ?? 'none')) === $refundStatus)->values();
        }

        return response()->json([
            'success' => true,
            'data' => $items->values(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Withdraw a pending refund request (organization owner/admin).
     * POST /api/v1/billing/refunds/{uuid}/withdraw
     */
    public function withdrawRefundRequest(Request $request, string $uuid): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Organization not found.'], 404);
        }

        try {
            $withdrawn = $this->billingService->withdrawRefundRequest(
                tenant: $tenant,
                refundUuid: $uuid,
                actorId: $request->user()?->id,
                ip: $request->ip()
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Refund request withdrawn.',
            'data' => $withdrawn,
        ]);
    }

    /**
     * Undo a scheduled end-of-period cancellation before expiration.
     * POST /api/v1/billing/subscriptions/{uuid}/resume
     */
    public function resumeSubscription(Request $request, string $uuid): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Organization not found.'], 404);
        }

        try {
            $result = $this->billingService->resumeSubscription(
                tenant: $tenant,
                subscriptionUuid: $uuid,
                actorId: $request->user()?->id,
                ip: $request->ip()
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['already_active']
                ? 'Subscription is already active.'
                : 'Subscription cancellation reversed. Your plan will remain active.',
            'data' => (new SubscriptionCancellationResource($result['subscription']))->resolve($request),
        ]);
    }

    /**
     * List platform subscription payments for the active tenant.
     * GET /api/v1/billing/payments
     */
    public function listPayments(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $paymentRelations = ['tenantSubscription:id,plan_name,billing_cycle', 'providerAccount:id,name,provider'];
        if (Schema::hasTable('subscription_payment_items')) {
            $paymentRelations[] = 'items';
        }

        $payments = SubscriptionPayment::with($paymentRelations)
            ->whereHas('tenantSubscription', fn ($q) => $q->where('tenant_id', (int) $tenantId))
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json(['success' => true, 'data' => $payments]);
    }

    /**
     * List refund requests submitted by the active tenant.
     * GET /api/v1/billing/refund-requests
     */
    public function listTenantRefundRequests(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        if (! Schema::hasTable('subscription_refund_requests')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $items = DB::table('subscription_refund_requests as r')
            ->leftJoin('subscription_payments as p', 'p.id', '=', 'r.subscription_payment_id')
            ->leftJoin('tenant_subscriptions as s', 's.id', '=', 'r.tenant_subscription_id')
            ->where('r.tenant_id', (int) $tenantId)
            ->orderByDesc('r.id')
            ->limit(50)
            ->get([
                'r.id',
                'r.uuid',
                'r.refund_reference',
                'r.tenant_id',
                'r.tenant_subscription_id',
                'r.subscription_payment_id',
                'r.refund_type',
                'r.original_amount',
                'r.requested_amount',
                'r.approved_amount',
                'r.refunded_amount',
                'r.currency',
                'r.reason',
                'r.details',
                'r.status',
                'r.provider_reference',
                'r.rejection_reason',
                'r.reviewed_at',
                'r.processed_at',
                'r.completed_at',
                'r.created_at',
                'p.uuid as payment_uuid',
                'p.merchant_reference',
                's.plan_name',
            ]);

        return response()->json(['success' => true, 'data' => $items]);
    }

    /**
     * Submit a refund request for a paid receipt (within configured refund window).
     * POST /api/v1/billing/payments/{uuid}/refund-request
     */
    public function storeRefundRequest(StoreRefundRequest $request, string $uuid): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Organization not found.'], 404);
        }

        $validated = $request->validated();

        try {
            $record = $this->billingService->requestRefund(
                tenant: $tenant,
                paymentUuid: $uuid,
                reason: (string) $validated['reason'],
                details: $validated['details'] ?? null,
                refundType: (string) ($validated['refund_type'] ?? 'full'),
                requestedAmount: isset($validated['requested_amount']) ? (float) $validated['requested_amount'] : null,
                actorId: $request->user()?->id,
                ip: $request->ip()
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Refund request submitted. Our billing team will review it shortly.',
            'data' => $record,
        ], 201);
    }

    /**
     * Super Admin list of customer refund requests across all tenants.
     * GET /api/v1/super-admin/billing/refund-requests
     */
    public function listAllRefundRequests(Request $request): JsonResponse
    {
        if (! Schema::hasTable('subscription_refund_requests')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $status = $request->query('status');
        $query = DB::table('subscription_refund_requests as r')
            ->leftJoin('tenants as t', 't.id', '=', 'r.tenant_id')
            ->leftJoin('subscription_payments as p', 'p.id', '=', 'r.subscription_payment_id')
            ->leftJoin('tenant_subscriptions as s', 's.id', '=', 'r.tenant_subscription_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.requested_by')
            ->orderByDesc('r.id')
            ->limit(100);

        if (is_string($status) && in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where('r.status', $status);
        }

        $items = $query->get([
            'r.*',
            't.name as tenant_name',
            't.company_code as tenant_code',
            'p.uuid as payment_uuid',
            'p.merchant_reference',
            'p.paid_amount as payment_paid_amount',
            's.plan_name',
            's.status as subscription_status',
            'u.name as requester_name',
            'u.email as requester_email',
        ]);

        return response()->json(['success' => true, 'data' => $items]);
    }

    /**
     * Super Admin approve (full/partial) or reject a refund request.
     * POST /api/v1/super-admin/billing/refund-requests/{uuid}/review
     */
    public function reviewRefundRequest(ReviewRefundRequest $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        if (! $actor) {
            return response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
        }

        $validated = $request->validated();

        try {
            $reviewed = $this->billingService->reviewRefundRequest(
                requestUuid: $uuid,
                approve: (bool) $validated['approve'],
                approvedAmount: isset($validated['approved_amount']) ? (float) $validated['approved_amount'] : null,
                providerReference: $validated['provider_reference'] ?? null,
                adminNotes: $validated['admin_notes'] ?? null,
                revokeAccess: (bool) ($validated['revoke_access'] ?? false),
                actor: $actor,
                ip: $request->ip()
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $reviewed->status === 'approved'
                ? 'Refund approved and recorded.'
                : 'Refund request rejected.',
            'data' => $reviewed,
        ]);
    }

    /**
     * Super Admin view of active, scheduled-for-cancellation, and cancelled subscriptions across all tenants.
     * GET /api/v1/super-admin/billing/cancellations
     */
    public function listSuperAdminCancellations(Request $request): JsonResponse
    {
        $filter = strtolower((string) $request->query('filter', 'all'));
        $hasCancelCol = Schema::hasColumn('tenant_subscriptions', 'cancel_at_period_end');

        $query = DB::table('tenant_subscriptions as s')
            ->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->whereIn('s.status', ['active', 'past_due', 'cancelled', 'suspended', 'expired'])
            ->orderByDesc('s.id')
            ->limit(150);

        if ($filter === 'scheduled' && $hasCancelCol) {
            $query->where('s.status', 'active')->where('s.cancel_at_period_end', true);
        } elseif ($filter === 'cancelled') {
            $query->where('s.status', 'cancelled');
        } elseif ($filter === 'active') {
            $query->where('s.status', 'active');
            if ($hasCancelCol) {
                $query->where('s.cancel_at_period_end', false);
            }
        }

        $rows = $query->get([
            's.id',
            's.uuid',
            's.tenant_id',
            's.plan_id',
            's.plan_name',
            's.plan_type',
            's.status',
            's.billing_cycle',
            's.agreed_price',
            's.currency',
            's.starts_at',
            's.expires_at',
            's.cancelled_at',
            $hasCancelCol ? 's.cancel_at_period_end' : DB::raw('0 as cancel_at_period_end'),
            $hasCancelCol ? 's.cancel_requested_at' : DB::raw('NULL as cancel_requested_at'),
            $hasCancelCol ? 's.cancellation_reason' : DB::raw('NULL as cancellation_reason'),
            $hasCancelCol ? 's.cancellation_feedback' : DB::raw('NULL as cancellation_feedback'),
            't.name as tenant_name',
            't.company_code as tenant_code',
            't.client_tier',
            't.status as workspace_status',
            't.max_outlets',
            't.max_users',
            't.max_registers',
        ]);

        $tenantIds = $rows->pluck('tenant_id')->unique()->values()->all();
        $outletsCount = empty($tenantIds) ? collect() : DB::table('outlets')
            ->whereIn('tenant_id', $tenantIds)
            ->groupBy('tenant_id')
            ->selectRaw('tenant_id, COUNT(*) as c')
            ->pluck('c', 'tenant_id');
        $usersCount = empty($tenantIds) ? collect() : DB::table('tenant_users')
            ->whereIn('tenant_id', $tenantIds)
            ->where('status', 'active')
            ->groupBy('tenant_id')
            ->selectRaw('tenant_id, COUNT(*) as c')
            ->pluck('c', 'tenant_id');

        $entitlements = app(ModuleEntitlementService::class);
        $modulesByTenant = [];
        foreach ($tenantIds as $tid) {
            try {
                $modulesByTenant[$tid] = $entitlements->getEnabledModulesForTenant((int) $tid);
            } catch (\Throwable) {
                $modulesByTenant[$tid] = [];
            }
        }

        $items = $rows->map(function ($row) use ($outletsCount, $usersCount, $modulesByTenant) {
            $tid = (int) $row->tenant_id;
            $row->cancel_at_period_end = (bool) ($row->cancel_at_period_end ?? false);
            $row->outlets_used = (int) ($outletsCount[$tid] ?? 0);
            $row->users_used = (int) ($usersCount[$tid] ?? 0);
            $row->licensed_modules = $modulesByTenant[$tid] ?? [];
            $row->licensed_modules_count = count($row->licensed_modules);

            return $row;
        })->values();

        return response()->json([
            'success' => true,
            'data' => $items,
        ]);
    }

    /**
     * Super Admin Cancel Subscription (period_end OR immediate).
     * POST /api/v1/super-admin/billing/subscriptions/{uuid}/cancel
     */
    public function superAdminCancelSubscription(SuperAdminCancelSubscriptionRequest $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        if (! $actor) {
            return response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
        }

        $validated = $request->validated();

        try {
            if ($validated['mode'] === 'immediate') {
                $result = $this->billingService->cancelSubscriptionImmediately(
                    subscriptionUuid: $uuid,
                    reason: (string) $validated['reason'],
                    feedback: $validated['feedback'] ?? null,
                    actor: $actor,
                    ip: $request->ip()
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Subscription cancelled immediately and default plan quotas restored.',
                    'data' => [
                        'subscription' => (new SubscriptionCancellationResource($result['subscription']))->resolve($request),
                        'quotas' => $result['quotas'],
                        'enabled_modules' => $result['enabled_modules'],
                    ],
                ]);
            }

            $subRow = DB::table('tenant_subscriptions')->where('uuid', $uuid)->first();
            if (! $subRow) {
                return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
            }
            $tenant = Tenant::findOrFail((int) $subRow->tenant_id);

            $result = $this->billingService->scheduleCancellation(
                tenant: $tenant,
                subscriptionUuid: $uuid,
                reason: (string) $validated['reason'],
                feedback: $validated['feedback'] ?? null,
                actorId: $actor->id,
                ip: $request->ip()
            );

            return response()->json([
                'success' => true,
                'message' => 'Subscription scheduled for cancellation at end of billing period.',
                'data' => [
                    'subscription' => (new SubscriptionCancellationResource($result['subscription']))->resolve($request),
                ],
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Super Admin Undo Scheduled Cancellation.
     * POST /api/v1/super-admin/billing/subscriptions/{uuid}/resume
     */
    public function superAdminResumeSubscription(Request $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        if (! $actor) {
            return response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
        }

        $subRow = DB::table('tenant_subscriptions')->where('uuid', $uuid)->first();
        if (! $subRow) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        try {
            $tenant = Tenant::findOrFail((int) $subRow->tenant_id);
            $result = $this->billingService->resumeSubscription(
                tenant: $tenant,
                subscriptionUuid: $uuid,
                actorId: $actor->id,
                ip: $request->ip()
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Scheduled cancellation reversed. Subscription remains active.',
            'data' => (new SubscriptionCancellationResource($result['subscription']))->resolve($request),
        ]);
    }

    /**
     * Super Admin Restore Default Plan (recalculate quotas & entitlements from remaining paid plans or free tier).
     * POST /api/v1/super-admin/billing/tenants/{tenantId}/restore-default-plan
     */
    public function superAdminRestoreDefaultPlan(Request $request, int $tenantId): JsonResponse
    {
        $actor = $request->user();
        if (! $actor) {
            return response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $this->billingService->restoreTenantDefaultPlan(
                tenantId: $tenantId,
                reason: $validated['reason'] ?? null,
                actor: $actor,
                ip: $request->ip()
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Organization not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Default plan quotas and module entitlements recalculated.',
            'data' => $result,
        ]);
    }

    /**
     * Receive and verify an incoming payment provider webhook.
     * POST /api/v1/billing/webhooks/{providerUuid}
     */
    public function handleProviderWebhook(Request $request, string $providerUuid): JsonResponse
    {
        $provider = PaymentProviderAccount::where('uuid', $providerUuid)
            ->where('is_active', true)
            ->first();

        if (! $provider) {
            return response()->json(['success' => false, 'message' => 'Provider account not found.'], 404);
        }

        $rawBody = $request->getContent();
        $signature = $request->header('X-Signature') ?? $request->header('X-Webhook-Signature');

        if (! $this->billingService->verifyWebhookSignature($provider, $rawBody, $signature)) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_WEBHOOK_SIGNATURE',
                'message' => 'Webhook signature verification failed.',
            ], 401);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['success' => false, 'message' => 'Invalid JSON webhook payload.'], 400);
        }

        $eventId = $payload['event_id'] ?? null;
        $eventType = $payload['event_type'] ?? 'payment.update';

        if (! is_string($eventId) || trim($eventId) === '' || mb_strlen($eventId) > 100) {
            return response()->json(['success' => false, 'message' => 'event_id is required.'], 422);
        }
        if (! is_string($eventType) || trim($eventType) === '' || mb_strlen($eventType) > 100) {
            return response()->json(['success' => false, 'message' => 'event_type must be a non-empty string of up to 100 characters.'], 422);
        }

        $startedAt = microtime(true);
        $result = $this->billingService->processWebhookEvent(
            providerAccount: $provider,
            eventId: $eventId,
            eventType: $eventType,
            payload: $payload,
            signature: $signature
        );
        $latencyMs = (int) max(1, round((microtime(true) - $startedAt) * 1000));

        try {
            $webhookEvent = SubscriptionPaymentWebhookEvent::where('provider_account_id', $provider->id)
                ->where('event_id', $eventId)
                ->first();
            $failed = $webhookEvent?->status === 'rejected';
            $deliveryKey = "webhook:{$provider->id}:{$eventId}";

            PlatformDeliveryLog::updateOrCreate(
                ['idempotency_key' => mb_strlen($deliveryKey) <= 120 ? $deliveryKey : 'webhook:'.hash('sha256', $deliveryKey)],
                [
                    'direction' => 'inbound',
                    'provider' => (string) $provider->provider,
                    'event_type' => $eventType,
                    'status' => $failed ? 'failed' : 'delivered',
                    'attempts' => (int) ($webhookEvent?->attempts ?? 1),
                    'latency_ms' => $latencyMs,
                    'http_status' => 200,
                    'destination_masked' => "provider:{$provider->uuid}",
                    'sanitized_payload' => $this->billingService->paymentEventFields($payload),
                    'last_error' => $failed ? $webhookEvent->error_message : null,
                    'source_table' => 'subscription_payment_webhook_events',
                    'source_id' => $webhookEvent?->id,
                    'request_id' => $request->header('X-Request-ID'),
                    'trace_id' => $request->header('X-Trace-ID'),
                ]
            );
        } catch (\Throwable) {
            // Never block webhook ACK on secondary log persistence
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    /**
     * List configured platform payment provider accounts (secrets hidden).
     * GET /api/v1/super-admin/billing/providers
     */
    public function listProviders(Request $request): JsonResponse
    {
        if (! UserAuthorizationService::hasPlatformPermission($request->user(), 'platform.billing.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform billing authorization required.'], 403);
        }

        $providers = PaymentProviderAccount::orderByDesc('id')->get();

        return response()->json(['success' => true, 'data' => $providers]);
    }

    /**
     * Create a platform payment provider account with encrypted credentials.
     * POST /api/v1/super-admin/billing/providers
     */
    public function storeProvider(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($actor)) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform super admin authorization required.'], 403);
        }

        if ($denied = $this->requireFreshBillingReauth($request, $actor)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', 'string', 'max:50'],
            'merchant_id' => ['required', 'string', 'max:100'],
            'environment' => ['required', 'in:sandbox,production'],
            'api_base_url' => ['required', 'url', 'max:255'],
            'api_key' => ['required', 'string', 'min:8'],
        ]);

        $providerName = strtolower($validated['provider']);
        if ($providerName === 'simulated' && ($validated['environment'] !== 'sandbox' || ! $this->billingService->allowsSimulation())) {
            return response()->json(['success' => false, 'message' => 'Simulated billing providers require an enabled test environment and sandbox account.'], 422);
        }

        $account = PaymentProviderAccount::create([
            'name' => $validated['name'],
            'provider' => $providerName,
            'merchant_id' => $validated['merchant_id'],
            'environment' => $validated['environment'],
            'api_base_url' => $validated['api_base_url'],
            'api_key_encrypted' => Crypt::encryptString($validated['api_key']),
            'is_active' => true,
        ]);

        if ($request->user() && class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $request->user()->id,
                $request->user()->name ?? $request->user()->email ?? 'super_admin',
                'billing.provider_created',
                'billing',
                $request->ip(),
                ['provider_uuid' => $account->uuid, 'provider' => $account->provider, 'environment' => $account->environment]
            );
        }

        return response()->json(['success' => true, 'data' => $account], 201);
    }

    public function updateProvider(Request $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($actor)) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform super admin authorization required.'], 403);
        }

        if ($denied = $this->requireFreshBillingReauth($request, $actor)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'api_key' => ['sometimes', 'required', 'string', 'min:8'],
        ]);
        $account = PaymentProviderAccount::where('uuid', $uuid)->first();
        if (! $account) {
            return response()->json(['success' => false, 'message' => 'Provider account not found.'], 404);
        }

        $fields = array_keys($validated);
        if (isset($validated['api_key'])) {
            $validated['api_key_encrypted'] = Crypt::encryptString($validated['api_key']);
            unset($validated['api_key']);
        }
        $account->update($validated);

        AuditLogController::log($actor->id, $actor->name ?? $actor->email, 'billing.provider_updated', 'billing', $request->ip(), [
            'provider_uuid' => $account->uuid,
            'fields' => $fields,
        ]);

        return response()->json(['success' => true, 'data' => $account]);
    }

    /**
     * Super-admin manual payment status override with mandatory audit reason.
     * POST /api/v1/super-admin/billing/payments/{uuid}/override
     */
    public function overridePayment(Request $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformPermission($actor, 'platform.billing.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform billing authorization required.'], 403);
        }

        if ($denied = $this->requireFreshBillingReauth($request, $actor)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', 'in:paid,failed,expired,refunded,reversed'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $payment = SubscriptionPayment::where('uuid', $uuid)->first();
        if (! $payment) {
            return response()->json(['success' => false, 'message' => 'Payment not found.'], 404);
        }

        $result = $this->billingService->manualOverridePayment(
            payment: $payment,
            targetStatus: $validated['status'],
            reason: $validated['reason'],
            actor: $request->user(),
            ip: $request->ip()
        );

        return response()->json(['success' => true, 'data' => $result]);
    }

    private function requireFreshBillingReauth(Request $request, $actor): ?JsonResponse
    {
        $passkeyService = app(PasskeyService::class);
        $sessionId = $passkeyService->resolveSessionId($request, $actor);
        $grantToken = (string) ($request->input('grant_token') ?? $request->header('X-Grant-Token') ?? $request->header('X-Reauth-Token') ?? '');

        if ($grantToken === '' || ! $passkeyService->consumeReauthGrantToken($actor, $sessionId, $grantToken, 'billing_admin')) {
            return response()->json([
                'success' => false,
                'code' => 'REAUTHENTICATION_REQUIRED',
                'message' => 'Fresh step-up reauthentication is required for privileged billing operations.',
            ], 403);
        }

        return null;
    }
}
