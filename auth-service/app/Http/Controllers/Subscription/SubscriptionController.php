<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - SaaS Subscription Inventory & Forecast Controller
 */

namespace App\Http\Controllers\Subscription;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SubscriptionQuotaMiddleware;
use App\Http\Requests\Subscription\StoreSubscriptionRequest;
use App\Http\Requests\Subscription\UpdateSubscriptionItemRequest;
use App\Http\Resources\Subscription\SaasSubscriptionResource;
use App\Models\Organization\Tenant;
use App\Models\Subscription\SaasSubscription;
use App\Models\Subscription\SaasSubscriptionAttachment;
use App\Models\Subscription\SaasSubscriptionCatalog;
use App\Models\Subscription\SaasSubscriptionCostSplit;
use App\Models\Subscription\SaasSubscriptionNotificationLog;
use App\Models\Subscription\SaasSubscriptionPriceHistory;
use App\Models\Subscription\SubscriptionBudget;
use App\Services\Subscription\CatalogMatcherService;
use App\Services\Subscription\IcsCalendarService;
use App\Services\Subscription\OptimizationInsightsService;
use App\Services\Subscription\RenewalDateEngine;
use App\Services\Subscription\SpendForecastService;
use App\Support\SchemaGuard;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SubscriptionController extends Controller
{
    public function __construct(
        protected RenewalDateEngine $renewalEngine,
        protected SpendForecastService $forecastService,
        protected CatalogMatcherService $catalogMatcher,
        protected OptimizationInsightsService $optimizationService,
        protected IcsCalendarService $icsService
    ) {}

    /**
     * List tenant SaaS subscriptions with search, filters, sorting, and KPI summary.
     * GET /api/v1/subscriptions
     */
    public function index(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $query = SaasSubscription::query()->forTenant($tenantId);

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        if ($request->filled('category')) {
            $query->where('category', (string) $request->query('category'));
        }
        if ($request->filled('billing_interval')) {
            $query->where('billing_interval', (string) $request->query('billing_interval'));
        }
        if ($request->filled('outlet_id')) {
            $query->where('outlet_id', (int) $request->query('outlet_id'));
        }
        if ($request->filled('q')) {
            $escaped = SchemaGuard::escapeLike(trim((string) $request->query('q')));
            $query->where(function ($sub) use ($escaped) {
                $sub->where('name', 'like', "%{$escaped}%")
                    ->orWhere('vendor_domain', 'like', "%{$escaped}%")
                    ->orWhere('category', 'like', "%{$escaped}%");
            });
        }

        $sortBy = (string) $request->query('sort_by', 'next_renewal_date');
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSorts = ['next_renewal_date', 'amount', 'name', 'category', 'created_at', 'status'];
        if (! in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'next_renewal_date';
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 50)));
        $paginator = $query->orderBy($sortBy, $sortDir)->paginate($perPage);

        $allTenantSubs = SaasSubscription::query()->forTenant($tenantId)->get();
        $summary = $this->forecastService->buildDashboardSummary($allTenantSubs);

        return response()->json([
            'success' => true,
            'data' => SaasSubscriptionResource::collection($paginator->items()),
            'summary' => $summary,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Create a new SaaS subscription with catalog auto-matching and renewal calculation.
     * POST /api/v1/subscriptions
     */
    public function store(StoreSubscriptionRequest $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $validated = $request->validated();

        if (! empty($validated['outlet_id'])) {
            $outletExists = DB::table('outlets')
                ->where('id', (int) $validated['outlet_id'])
                ->where('tenant_id', $tenantId)
                ->exists();
            if (! $outletExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selected outlet does not belong to the active tenant.',
                ], 422);
            }
        }

        $reactivating = isset($validated['status'])
            && in_array($validated['status'], ['active', 'trial'], true)
            && ! in_array($subscription->status, ['active', 'trial'], true);

        if ($reactivating) {
            $blocked = DB::transaction(fn () => SubscriptionQuotaMiddleware::exceedsFreeQuota($tenantId, 1));
            if ($blocked) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUBSCRIPTION_QUOTA_REACHED',
                    'message' => 'Free Forever plan allows up to 5 active tracked subscriptions. Upgrade to Pro or Enterprise for unlimited tracking.',
                    'limit' => SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT,
                ], 402);
            }
        }

        if (! empty($validated['outlet_id'])) {
            $outletExists = DB::table('outlets')
                ->where('id', (int) $validated['outlet_id'])
                ->where('tenant_id', $tenantId)
                ->exists();
            if (! $outletExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selected outlet does not belong to the active tenant.',
                ], 422);
            }
        }

        $reactivating = isset($validated['status'])
            && in_array($validated['status'], ['active', 'trial'], true)
            && ! in_array($subscription->status, ['active', 'trial'], true);

        if ($reactivating) {
            $blocked = DB::transaction(fn () => SubscriptionQuotaMiddleware::exceedsFreeQuota($tenantId, 1));
            if ($blocked) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUBSCRIPTION_QUOTA_REACHED',
                    'message' => 'Free Forever plan allows up to 5 active tracked subscriptions. Upgrade to Pro or Enterprise for unlimited tracking.',
                    'limit' => SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT,
                ], 402);
            }
        }

        if (! empty($validated['outlet_id'])) {
            $outletExists = DB::table('outlets')
                ->where('id', (int) $validated['outlet_id'])
                ->where('tenant_id', $tenantId)
                ->exists();
            if (! $outletExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selected outlet does not belong to the active tenant.',
                ], 422);
            }
        }

        $matched = $this->catalogMatcher->match(
            $validated['name'],
            $validated['vendor_domain'] ?? null,
            $validated['catalog_id'] ?? null
        );

        $startDate = Carbon::parse($validated['start_date'])->startOfDay();
        $anchorDay = $startDate->day;
        $nextRenewal = ! empty($validated['next_renewal_date'])
            ? Carbon::parse($validated['next_renewal_date'])->startOfDay()
            : $this->renewalEngine->nextUpcomingDate($startDate, $validated['billing_interval'], $anchorDay);

        $quotaReached = false;
        $currentCount = 0;

        $subscription = DB::transaction(function () use ($tenantId, $validated, $matched, $startDate, $anchorDay, $nextRenewal, $request, &$quotaReached, &$currentCount) {
            $tenant = Tenant::where('id', $tenantId)->lockForUpdate()->first();
            $status = $validated['status'] ?? 'active';

            if ($tenant && $tenant->client_tier === 'free_personal' && in_array($status, ['active', 'trial'], true)) {
                $currentCount = SaasSubscription::query()
                    ->forTenant($tenantId)
                    ->whereIn('status', ['active', 'trial'])
                    ->count();

                if ($currentCount >= SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT) {
                    $quotaReached = true;

                    return null;
                }
            }

            $created = SaasSubscription::create([
                'tenant_id' => $tenantId,
                'outlet_id' => $validated['outlet_id'] ?? null,
                'catalog_id' => $validated['catalog_id'] ?? $matched['catalog_id'],
                'name' => $validated['name'],
                'vendor_domain' => $matched['vendor_domain'],
                'logo_url' => $validated['logo_url'] ?? $matched['logo_url'],
                'category' => $validated['category'] ?? $matched['category'] ?? 'Productivity',
                'amount' => $validated['amount'],
                'currency' => strtoupper($validated['currency'] ?? 'USD'),
                'billing_interval' => $validated['billing_interval'],
                'billing_anchor_day' => $anchorDay,
                'start_date' => $startDate->toDateString(),
                'next_renewal_date' => $nextRenewal->toDateString(),
                'trial_ends_at' => $validated['trial_ends_at'] ?? null,
                'payment_method' => $validated['payment_method'] ?? null,
                'seats_purchased' => $validated['seats_purchased'] ?? 1,
                'seats_assigned' => $validated['seats_assigned'] ?? 1,
                'rating' => $validated['rating'] ?? null,
                'status' => $status,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $request->user()?->id,
            ]);

            SaasSubscriptionPriceHistory::create([
                'tenant_id' => $tenantId,
                'saas_subscription_id' => $created->id,
                'old_amount' => $created->amount,
                'new_amount' => $created->amount,
                'currency' => $created->currency,
                'variance_pct' => 0,
                'source' => 'manual',
                'recorded_at' => now(),
                'changed_by' => $request->user()?->id,
            ]);

            return $created;
        });

        if ($quotaReached || ! $subscription) {
            return response()->json([
                'success' => false,
                'code' => 'SUBSCRIPTION_QUOTA_REACHED',
                'message' => 'Free Forever plan allows up to 5 active tracked subscriptions. Upgrade to Pro or Enterprise for unlimited tracking.',
                'limit' => SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT,
                'current_count' => $currentCount,
            ], 402);
        }

        return response()->json([
            'success' => true,
            'message' => 'Subscription created successfully.',
            'data' => new SaasSubscriptionResource($subscription),
        ], 201);
    }

    /**
     * Show a single subscription by numeric ID or UUID.
     * GET /api/v1/subscriptions/{id}
     */
    public function show(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);

        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => new SaasSubscriptionResource($subscription),
        ]);
    }

    /**
     * Update a subscription by numeric ID or UUID.
     * PUT/PATCH /api/v1/subscriptions/{id}
     */
    public function update(UpdateSubscriptionItemRequest $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);

        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $validated = $request->validated();

        if (! empty($validated['outlet_id'])) {
            $outletExists = DB::table('outlets')
                ->where('id', (int) $validated['outlet_id'])
                ->where('tenant_id', $tenantId)
                ->exists();
            if (! $outletExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selected outlet does not belong to the active tenant.',
                ], 422);
            }
        }

        $reactivating = isset($validated['status'])
            && in_array($validated['status'], ['active', 'trial'], true)
            && ! in_array($subscription->status, ['active', 'trial'], true);

        if ($reactivating) {
            $blocked = DB::transaction(fn () => SubscriptionQuotaMiddleware::exceedsFreeQuota($tenantId, 1));
            if ($blocked) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUBSCRIPTION_QUOTA_REACHED',
                    'message' => 'Free Forever plan allows up to 5 active tracked subscriptions. Upgrade to Pro or Enterprise for unlimited tracking.',
                    'limit' => SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT,
                ], 402);
            }
        }

        if (! empty($validated['outlet_id'])) {
            $outletExists = DB::table('outlets')
                ->where('id', (int) $validated['outlet_id'])
                ->where('tenant_id', $tenantId)
                ->exists();
            if (! $outletExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selected outlet does not belong to the active tenant.',
                ], 422);
            }
        }

        $reactivating = isset($validated['status'])
            && in_array($validated['status'], ['active', 'trial'], true)
            && ! in_array($subscription->status, ['active', 'trial'], true);

        if ($reactivating) {
            $blocked = DB::transaction(fn () => SubscriptionQuotaMiddleware::exceedsFreeQuota($tenantId, 1));
            if ($blocked) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUBSCRIPTION_QUOTA_REACHED',
                    'message' => 'Free Forever plan allows up to 5 active tracked subscriptions. Upgrade to Pro or Enterprise for unlimited tracking.',
                    'limit' => SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT,
                ], 402);
            }
        }

        if (array_key_exists('vendor_domain', $validated) || array_key_exists('catalog_id', $validated)) {
            $matched = $this->catalogMatcher->match(
                $validated['name'] ?? $subscription->name,
                $validated['vendor_domain'] ?? $subscription->vendor_domain,
                $validated['catalog_id'] ?? $subscription->catalog_id
            );
            $validated['vendor_domain'] = $matched['vendor_domain'];
            if (empty($validated['logo_url'])) {
                $validated['logo_url'] = $matched['logo_url'];
            }
            if (empty($validated['catalog_id'])) {
                $validated['catalog_id'] = $matched['catalog_id'];
            }
        }

        if (isset($validated['currency'])) {
            $validated['currency'] = strtoupper($validated['currency']);
        }

        if ((isset($validated['start_date']) || isset($validated['billing_interval'])) && empty($validated['next_renewal_date'])) {
            $start = Carbon::parse($validated['start_date'] ?? $subscription->start_date)->startOfDay();
            $interval = $validated['billing_interval'] ?? $subscription->billing_interval;
            $anchor = $start->day;
            $validated['billing_anchor_day'] = $anchor;
            $validated['next_renewal_date'] = $this->renewalEngine->nextUpcomingDate($start, $interval, $anchor)->toDateString();
        }

        $oldAmount = (float) $subscription->amount;
        $subscription->update($validated);
        $newAmount = (float) $subscription->amount;

        if (abs($newAmount - $oldAmount) > 0.001) {
            $variancePct = $oldAmount > 0 ? round((($newAmount - $oldAmount) / $oldAmount) * 100, 2) : 0;
            SaasSubscriptionPriceHistory::create([
                'tenant_id' => $tenantId,
                'saas_subscription_id' => $subscription->id,
                'old_amount' => $oldAmount,
                'new_amount' => $newAmount,
                'currency' => $subscription->currency,
                'variance_pct' => $variancePct,
                'source' => 'manual',
                'recorded_at' => now(),
                'changed_by' => $request->user()?->id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Subscription updated successfully.',
            'data' => new SaasSubscriptionResource($subscription->fresh()),
        ]);
    }

    /**
     * Soft-delete a subscription by numeric ID or UUID.
     * DELETE /api/v1/subscriptions/{id}
     */
    public function destroy(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);

        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $subscription->delete();

        return response()->json([
            'success' => true,
            'message' => 'Subscription deleted successfully.',
        ]);
    }

    /**
     * Return 12-month forecast, KPIs, and rolling 30/60/90-day renewal queue.
     * GET /api/v1/subscriptions/forecast
     */
    public function forecast(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $subs = SaasSubscription::query()->forTenant($tenantId)->get();
        $summary = $this->forecastService->buildDashboardSummary($subs);

        $today = Carbon::today();
        $in90Days = $today->copy()->addDays(90);

        $upcoming = $subs
            ->filter(fn ($s) => in_array($s->status, ['active', 'trial'], true) && $s->next_renewal_date !== null)
            ->filter(fn ($s) => Carbon::parse($s->next_renewal_date)->between($today, $in90Days))
            ->sortBy('next_renewal_date')
            ->values();

        return response()->json([
            'success' => true,
            'data' => array_merge($summary, [
                'upcoming_90_days' => SaasSubscriptionResource::collection($upcoming),
            ]),
        ]);
    }

    /**
     * Search verified SaaS catalog for quick-select & logo resolution.
     * GET /api/v1/subscriptions/catalog
     */
    public function catalog(Request $request)
    {
        $query = SaasSubscriptionCatalog::query()->orderBy('name', 'asc');

        if ($request->filled('q')) {
            $escaped = SchemaGuard::escapeLike(trim((string) $request->query('q')));
            $query->where(function ($sub) use ($escaped) {
                $sub->where('name', 'like', "%{$escaped}%")
                    ->orWhere('domain', 'like', "%{$escaped}%")
                    ->orWhere('category', 'like', "%{$escaped}%");
            });
        }

        if ($request->filled('category')) {
            $query->where('category', (string) $request->query('category'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->limit(50)->get(),
        ]);
    }

    /**
     * List recent renewal/trial alerts for the active tenant.
     * GET /api/v1/subscriptions/alerts
     */
    public function alerts(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $logs = SaasSubscriptionNotificationLog::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('sent_at')
            ->limit(30)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $logs,
        ]);
    }

    /**
     * Return optimization insights, duplicate tools, ghost software, seat waste & price hikes.
     * GET /api/v1/subscriptions/insights
     */
    public function insights(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $subs = SaasSubscription::query()->forTenant($tenantId)->get();

        return response()->json([
            'success' => true,
            'data' => $this->optimizationService->analyze($tenantId, $subs),
        ]);
    }

    /**
     * Return price history for a specific subscription.
     * GET /api/v1/subscriptions/{id}/price-history
     */
    public function priceHistory(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);
        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $subscription->priceHistories()->get(),
        ]);
    }

    /**
     * List branch/department cost splits for a subscription.
     * GET /api/v1/subscriptions/{id}/splits
     */
    public function getSplits(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);
        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $subscription->costSplits()->get(),
        ]);
    }

    /**
     * Save departmental/outlet cost splits (percentages must sum to 100%).
     * POST /api/v1/subscriptions/{id}/splits
     */
    public function saveSplits(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);
        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $validated = $request->validate([
            'splits' => ['required', 'array', 'min:1'],
            'splits.*.target_type' => ['required', 'in:department,outlet'],
            'splits.*.target_id' => ['nullable', 'integer'],
            'splits.*.target_name' => ['required', 'string', 'max:120'],
            'splits.*.split_percentage' => ['required', 'numeric', 'min:0.01', 'max:100'],
        ]);

        // Verify tenant ownership of any referenced outlet or department targets
        foreach ($validated['splits'] as $split) {
            if (! empty($split['target_id'])) {
                $table = $split['target_type'] === 'outlet' ? 'outlets' : 'departments';
                $belongs = DB::table($table)
                    ->where('id', (int) $split['target_id'])
                    ->where('tenant_id', $tenantId)
                    ->exists();
                if (! $belongs) {
                    return response()->json([
                        'success' => false,
                        'message' => "Split target {$split['target_type']} does not belong to the active tenant.",
                    ], 422);
                }
            }
        }

        // Compute percentage sum and allocations using integer minor units (cents)
        $totalPctBps = 0;
        foreach ($validated['splits'] as $split) {
            $totalPctBps += (int) round(((float) $split['split_percentage']) * 100);
        }
        if ($totalPctBps !== 10000) {
            return response()->json([
                'success' => false,
                'message' => 'Split percentages must sum to 100%.',
            ], 422);
        }

        $totalCents = (int) round(((float) $subscription->amount) * 100);

        DB::transaction(function () use ($tenantId, $subscription, $validated, $totalCents) {
            SaasSubscriptionCostSplit::where('tenant_id', $tenantId)
                ->where('saas_subscription_id', $subscription->id)
                ->delete();

            $remainingCents = $totalCents;
            $lastIndex = count($validated['splits']) - 1;

            foreach ($validated['splits'] as $index => $split) {
                $pctBps = (int) round(((float) $split['split_percentage']) * 100);
                if ($index === $lastIndex) {
                    $allocCents = $remainingCents;
                } else {
                    $allocCents = (int) round(($totalCents * $pctBps) / 10000);
                    $remainingCents -= $allocCents;
                }

                SaasSubscriptionCostSplit::create([
                    'tenant_id' => $tenantId,
                    'saas_subscription_id' => $subscription->id,
                    'target_type' => $split['target_type'],
                    'target_id' => $split['target_id'] ?? null,
                    'target_name' => $split['target_name'],
                    'split_percentage' => number_format($pctBps / 100, 2, '.', ''),
                    'allocated_amount' => number_format($allocCents / 100, 2, '.', ''),
                ]);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Cost splits saved successfully.',
            'data' => $subscription->costSplits()->get(),
        ]);
    }

    /**
     * List subscription budgets with live utilization against 80% / 100% thresholds.
     * GET /api/v1/subscriptions/budgets
     */
    public function budgets(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $subs = SaasSubscription::query()->forTenant($tenantId)->where('status', 'active')->get();
        $summary = $this->forecastService->buildDashboardSummary($subs);
        $monthlyBurn = (float) ($summary['kpis']['monthly_burn'] ?? 0);
        $annualBurn = (float) ($summary['kpis']['annualized_spend'] ?? 0);

        $budgets = SubscriptionBudget::query()
            ->forTenant($tenantId)
            ->orderByDesc('created_at')
            ->get()
            ->map(function (SubscriptionBudget $b) use ($monthlyBurn, $annualBurn) {
                $spend = $b->period === 'annual' ? $annualBurn : $monthlyBurn;
                $limit = (float) $b->budget_amount;
                $pct = $limit > 0 ? round(($spend / $limit) * 100, 1) : 0.0;
                $warnPct = (float) $b->warning_threshold_pct;
                $state = $pct >= 100 ? 'exceeded_100' : ($pct >= $warnPct ? 'warning_80' : 'ok');

                return [
                    'id' => $b->id,
                    'tenant_id' => $b->tenant_id,
                    'budget_amount' => $limit,
                    'currency' => $b->currency,
                    'period' => $b->period,
                    'warning_threshold_pct' => $warnPct,
                    'is_enforced' => $b->is_enforced,
                    'current_spend' => round($spend, 2),
                    'utilization_pct' => $pct,
                    'threshold_status' => $state,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $budgets,
        ]);
    }

    /**
     * Create or update a spending ceiling budget.
     * POST /api/v1/subscriptions/budgets
     */
    public function storeBudget(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $validated = $request->validate([
            'budget_amount' => ['required', 'numeric', 'min:1'],
            'currency' => ['nullable', 'string', 'size:3'],
            'period' => ['nullable', 'in:monthly,annual'],
            'warning_threshold_pct' => ['nullable', 'numeric', 'min:10', 'max:99'],
            'is_enforced' => ['nullable', 'boolean'],
        ]);

        $budget = SubscriptionBudget::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'period' => $validated['period'] ?? 'monthly',
            ],
            [
                'budget_amount' => $validated['budget_amount'],
                'currency' => strtoupper($validated['currency'] ?? 'USD'),
                'warning_threshold_pct' => $validated['warning_threshold_pct'] ?? 80.00,
                'is_enforced' => (bool) ($validated['is_enforced'] ?? false),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Subscription budget saved.',
            'data' => $budget,
        ], 201);
    }

    /**
     * Delete a subscription budget.
     * DELETE /api/v1/subscriptions/budgets/{budgetId}
     */
    public function destroyBudget(Request $request, int $budgetId)
    {
        $tenantId = $this->requireTenantId($request);
        $budget = SubscriptionBudget::query()->forTenant((int) $tenantId)->find($budgetId);
        if (! $budget) {
            return response()->json(['success' => false, 'message' => 'Budget not found.'], 404);
        }

        $budget->delete();

        return response()->json(['success' => true, 'message' => 'Budget removed.']);
    }

    /**
     * Export upcoming renewals as an iCalendar (.ics) feed.
     * GET /api/v1/subscriptions/calendar/feed.ics
     */
    public function calendarFeed(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response('Tenant context is required.', 422);
        }

        $subs = SaasSubscription::query()->forTenant($tenantId)->get();
        $ics = $this->icsService->generateFeed($subs);

        return response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="codebridges-subscriptions.ics"',
        ]);
    }

    /**
     * Export subscription inventory as CSV.
     * GET /api/v1/subscriptions/export/csv
     */
    public function exportCsv(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response('Tenant context is required.', 422);
        }

        $subs = SaasSubscription::query()->forTenant($tenantId)->orderBy('next_renewal_date')->get();
        $lines = ['Name,Domain,Category,Amount,Currency,Interval,Next Renewal,Seats Assigned,Seats Purchased,Status'];

        foreach ($subs as $s) {
            $lines[] = implode(',', [
                '"'.str_replace('"', '""', $s->name).'"',
                '"'.str_replace('"', '""', (string) $s->vendor_domain).'"',
                '"'.str_replace('"', '""', $s->category).'"',
                $s->amount,
                $s->currency,
                $s->billing_interval,
                $s->next_renewal_date ? Carbon::parse($s->next_renewal_date)->toDateString() : '',
                $s->seats_assigned,
                $s->seats_purchased,
                $s->status,
            ]);
        }

        return response(implode("\r\n", $lines)."\r\n", 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="saas-subscriptions.csv"',
        ]);
    }

    /**
     * List contract/receipt attachments for a subscription.
     * GET /api/v1/subscriptions/{id}/attachments
     */
    public function listAttachments(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);
        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $subscription->attachments()->get(),
        ]);
    }

    /**
     * Upload a contract or invoice receipt attachment (max 10 MB).
     * POST /api/v1/subscriptions/{id}/attachments
     */
    public function uploadAttachment(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);
        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:10240'],
            'document_type' => ['nullable', 'in:contract,receipt,other'],
        ]);

        $file = $request->file('file');
        $disk = config('filesystems.default', 'local');
        $path = $file->store("tenants/{$tenantId}/subscriptions/{$subscription->id}", $disk);

        $attachment = SaasSubscriptionAttachment::create([
            'tenant_id' => $tenantId,
            'saas_subscription_id' => $subscription->id,
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'mime_type' => (string) $file->getClientMimeType(),
            'file_size' => (int) $file->getSize(),
            'document_type' => $request->input('document_type', 'contract'),
            'uploaded_by' => $request->user()?->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Attachment uploaded successfully.',
            'data' => $attachment,
        ], 201);
    }

    /**
     * Download an attachment by ID or UUID.
     * GET /api/v1/subscriptions/{id}/attachments/{attachmentId}/download
     */
    public function downloadAttachment(Request $request, string $id, string $attachmentId)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);
        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $attachment = SaasSubscriptionAttachment::query()
            ->where('tenant_id', $tenantId)
            ->where('saas_subscription_id', $subscription->id)
            ->where(fn ($q) => ctype_digit($attachmentId) ? $q->where('id', (int) $attachmentId) : $q->where('uuid', $attachmentId))
            ->first();

        if (! $attachment) {
            return response()->json(['success' => false, 'message' => 'Attachment not found.'], 404);
        }

        $disk = config('filesystems.default', 'local');
        if (! Storage::disk($disk)->exists($attachment->file_path)) {
            return response()->json(['success' => false, 'message' => 'File missing from storage.'], 404);
        }

        return Storage::disk($disk)->download($attachment->file_path, $attachment->file_name);
    }

    /**
     * Delete an attachment by ID or UUID.
     * DELETE /api/v1/subscriptions/{id}/attachments/{attachmentId}
     */
    public function deleteAttachment(Request $request, string $id, string $attachmentId)
    {
        $tenantId = $this->requireTenantId($request);
        $subscription = $this->findTenantSubscription($tenantId, $id);
        if (! $subscription) {
            return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
        }

        $attachment = SaasSubscriptionAttachment::query()
            ->where('tenant_id', $tenantId)
            ->where('saas_subscription_id', $subscription->id)
            ->where(fn ($q) => ctype_digit($attachmentId) ? $q->where('id', (int) $attachmentId) : $q->where('uuid', $attachmentId))
            ->first();

        if (! $attachment) {
            return response()->json(['success' => false, 'message' => 'Attachment not found.'], 404);
        }

        $disk = config('filesystems.default', 'local');
        Storage::disk($disk)->delete($attachment->file_path);
        $attachment->delete();

        return response()->json(['success' => true, 'message' => 'Attachment deleted.']);
    }

    protected function requireTenantId(Request $request): ?int
    {
        $tenantId = $this->getTenantId($request);
        if (empty($tenantId) || $tenantId === 'all') {
            $user = $request->user();
            $tenantId = $user?->tenant_id;
        }

        return $tenantId ? (int) $tenantId : null;
    }

    protected function findTenantSubscription(?int $tenantId, string $identifier): ?SaasSubscription
    {
        if (! $tenantId) {
            return null;
        }

        return SaasSubscription::query()
            ->forTenant($tenantId)
            ->where(function ($q) use ($identifier) {
                if (ctype_digit($identifier)) {
                    $q->where('id', (int) $identifier);
                } else {
                    $q->where('uuid', $identifier);
                }
            })
            ->first();
    }
}
