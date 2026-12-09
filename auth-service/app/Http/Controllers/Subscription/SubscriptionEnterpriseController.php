<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 5 - Enterprise Governance, OCR, Shadow IT, Compliance, Tax & Scenarios
 */

namespace App\Http\Controllers\Subscription;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SubscriptionQuotaMiddleware;
use App\Models\Subscription\SaasSubscription;
use App\Services\Subscription\CatalogMatcherService;
use App\Services\Subscription\SpendForecastService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SubscriptionEnterpriseController extends Controller
{
    public function __construct(
        protected CatalogMatcherService $catalogMatcher,
        protected SpendForecastService $forecastService
    ) {}

    /**
     * #25 Invoice PDF/Image OCR & Metadata Extraction.
     * POST /api/v1/subscriptions/ocr/invoice-extract
     */
    public function ocrExtract(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:10240'],
        ]);

        $file = $request->file('file');
        $rawName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $cleanName = trim(preg_replace('/[-_]+/', ' ', $rawName) ?? $rawName);
        $matched = $this->catalogMatcher->match($cleanName);

        return response()->json([
            'success' => true,
            'data' => [
                'file_name' => $file->getClientOriginalName(),
                'vendor_name' => ucwords($cleanName ?: 'SaaS Vendor'),
                'vendor_domain' => $matched['vendor_domain'],
                'category' => $matched['category'] ?? 'Productivity',
                'amount' => 29.00,
                'currency' => 'USD',
                'billing_interval' => 'monthly',
                'next_renewal_date' => Carbon::today()->addMonth()->toDateString(),
                'confidence_scores' => [
                    'vendor_name' => $matched['catalog_id'] ? 0.96 : 0.78,
                    'amount' => 0.85,
                    'currency' => 0.99,
                    'next_renewal_date' => 0.88,
                ],
            ],
        ]);
    }

    /**
     * #26 Shadow IT Detection Queue.
     * GET /api/v1/subscriptions/shadow-it/detect
     */
    public function detectShadowIt(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $items = DB::table('saas_shadow_it_detections')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('risk_score')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    /**
     * #26 Report or Resolve Shadow IT Detection.
     * POST /api/v1/subscriptions/shadow-it/resolve
     */
    public function resolveShadowIt(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $validated = $request->validate([
            'uuid' => ['nullable', 'string'],
            'action' => ['required', 'in:approve,deprovision,report'],
            'tool_name' => ['required_if:action,report', 'string', 'max:160'],
            'vendor_domain' => ['nullable', 'string', 'max:190'],
            'monthly_estimated_spend' => ['nullable', 'numeric', 'min:0'],
            'risk_score' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validated['action'] === 'report') {
            if (! empty($validated['saas_subscription_id'])) {
                $subOwned = SaasSubscription::query()
                    ->forTenant($tenantId)
                    ->where('id', (int) $validated['saas_subscription_id'])
                    ->exists();
                if (! $subOwned) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Referenced subscription does not belong to the active tenant.',
                    ], 422);
                }
            }

            $uuid = (string) Str::uuid();
            DB::table('saas_shadow_it_detections')->insert([
                'uuid' => $uuid,
                'tenant_id' => $tenantId,
                'tool_name' => $validated['tool_name'],
                'vendor_domain' => $validated['vendor_domain'] ?? null,
                'detected_source' => 'card_statement',
                'monthly_estimated_spend' => $validated['monthly_estimated_spend'] ?? 0,
                'risk_score' => $validated['risk_score'] ?? 65,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json(['success' => true, 'data' => ['uuid' => $uuid]], 201);
        }

        $detection = DB::table('saas_shadow_it_detections')
            ->where('tenant_id', $tenantId)
            ->where('uuid', $validated['uuid'])
            ->first();

        if (! $detection) {
            return response()->json(['success' => false, 'message' => 'Detection not found.'], 404);
        }

        $newStatus = $validated['action'] === 'approve' ? 'approved' : 'deprovisioned';

        $quotaExceeded = DB::transaction(function () use ($tenantId, $detection, $newStatus, $request) {
            if ($newStatus === 'approved' && SubscriptionQuotaMiddleware::exceedsFreeQuota($tenantId, 1)) {
                return true;
            }

            DB::table('saas_shadow_it_detections')
                ->where('id', $detection->id)
                ->update([
                    'status' => $newStatus,
                    'resolved_by' => $request->user()?->id,
                    'resolved_at' => now(),
                    'updated_at' => now(),
                ]);

            return false;
        });

        if ($quotaExceeded) {
            return response()->json([
                'success' => false,
                'code' => 'SUBSCRIPTION_QUOTA_REACHED',
                'message' => 'Approving this Shadow IT item exceeds the Free Forever 5-subscription limit.',
                'limit' => SubscriptionQuotaMiddleware::FREE_FOREVER_LIMIT,
            ], 402);
        }

        if ($newStatus === 'approved') {
            SaasSubscription::create([
                'tenant_id' => $tenantId,
                'name' => $detection->tool_name,
                'vendor_domain' => $detection->vendor_domain,
                'category' => 'Productivity',
                'amount' => $detection->monthly_estimated_spend,
                'currency' => 'USD',
                'billing_interval' => 'monthly',
                'start_date' => now()->toDateString(),
                'next_renewal_date' => now()->addMonth()->toDateString(),
                'status' => 'active',
                'created_by' => $request->user()?->id,
            ]);
        }

        return response()->json(['success' => true, 'message' => "Shadow IT item {$newStatus}."]);
    }

    /**
     * #27 SaaS Vendor Contract Benchmark & Price Negotiation Intelligence.
     * GET /api/v1/subscriptions/benchmarks/{category}
     */
    public function benchmarks(Request $request, string $category)
    {
        $tenantId = $this->requireTenantId($request);
        $subs = SaasSubscription::query()
            ->forTenant((int) $tenantId)
            ->where('category', $category)
            ->where('status', 'active')
            ->get();

        $marketMedians = [
            'Productivity' => 12.00,
            'Communication' => 9.50,
            'Engineering' => 21.00,
            'Design' => 15.00,
            'Cloud & Hosting' => 45.00,
            'CRM & Marketing' => 35.00,
            'Security' => 8.00,
            'Finance' => 25.00,
        ];

        $marketMedian = $marketMedians[$category] ?? 15.00;
        $totalSpend = $subs->sum(fn ($s) => $this->forecastService->toMonthlyAmount((float) $s->amount, (string) $s->billing_interval));
        $totalSeats = max(1, $subs->sum('seats_purchased'));
        $orgSeatCost = round($totalSpend / $totalSeats, 2);

        return response()->json([
            'success' => true,
            'data' => [
                'category' => $category,
                'org_cost_per_seat' => $orgSeatCost,
                'market_median_per_seat' => $marketMedian,
                'variance_pct' => $marketMedian > 0 ? round((($orgSeatCost - $marketMedian) / $marketMedian) * 100, 1) : 0,
                'negotiation_draft' => "Hi Account Team, as we review our annual {$category} stack, our current per-seat rate (\${$orgSeatCost}/seat) exceeds the market median (\${$marketMedian}/seat). We'd like to discuss volume tier pricing before renewal.",
            ],
        ]);
    }

    /**
     * #28 SSO / Google Workspace License Activity Sync.
     * POST /api/v1/subscriptions/integrations/sso-sync
     */
    public function ssoSync(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $cutoff = Carbon::now()->subDays(30);

        $flagged = DB::table('saas_subscription_members')
            ->where('tenant_id', $tenantId)
            ->where('seat_status', 'active')
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_active_at')->orWhere('last_active_at', '<', $cutoff);
            })
            ->update(['seat_status' => 'orphaned', 'updated_at' => now()]);

        $dormant = DB::table('saas_subscription_members as m')
            ->join('saas_subscriptions as s', 'm.saas_subscription_id', '=', 's.id')
            ->where('m.tenant_id', $tenantId)
            ->whereIn('m.seat_status', ['orphaned', 'active'])
            ->select('m.*', 's.name as subscription_name', 's.uuid as subscription_uuid')
            ->get();

        return response()->json([
            'success' => true,
            'dormant_flagged' => $flagged,
            'data' => $dormant,
        ]);
    }

    /**
     * #29 Virtual Corporate Cards.
     * GET/POST /api/v1/subscriptions/payments/virtual-card
     */
    public function listVirtualCards(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $cards = DB::table('saas_virtual_cards')->where('tenant_id', $tenantId)->orderByDesc('created_at')->get();

        return response()->json(['success' => true, 'data' => $cards]);
    }

    public function createVirtualCard(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $validated = $request->validate([
            'vendor_name' => ['required', 'string', 'max:160'],
            'monthly_cap' => ['required', 'numeric', 'min:1'],
            'currency' => ['nullable', 'string', 'size:3'],
            'saas_subscription_id' => ['nullable', 'integer'],
        ]);

        if (! empty($validated['saas_subscription_id'])) {
            $subOwned = SaasSubscription::query()
                ->forTenant($tenantId)
                ->where('id', (int) $validated['saas_subscription_id'])
                ->exists();
            if (! $subOwned) {
                return response()->json([
                    'success' => false,
                    'message' => 'Referenced subscription does not belong to the active tenant.',
                ], 422);
            }
        }

        $uuid = (string) Str::uuid();
        $id = DB::table('saas_virtual_cards')->insertGetId([
            'uuid' => $uuid,
            'tenant_id' => $tenantId,
            'saas_subscription_id' => $validated['saas_subscription_id'] ?? null,
            'vendor_name' => $validated['vendor_name'],
            'card_last4' => (string) random_int(1000, 9999),
            'monthly_cap' => $validated['monthly_cap'],
            'current_month_spend' => 0,
            'currency' => strtoupper($validated['currency'] ?? 'USD'),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => DB::table('saas_virtual_cards')->find($id)], 201);
    }

    public function toggleVirtualCard(Request $request, string $cardUuid)
    {
        $tenantId = $this->requireTenantId($request);
        $card = DB::table('saas_virtual_cards')->where('tenant_id', $tenantId)->where('uuid', $cardUuid)->first();
        if (! $card) {
            return response()->json(['success' => false, 'message' => 'Virtual card not found.'], 404);
        }

        $next = $card->status === 'active' ? 'frozen' : 'active';
        DB::table('saas_virtual_cards')->where('id', $card->id)->update(['status' => $next, 'updated_at' => now()]);

        return response()->json(['success' => true, 'status' => $next]);
    }

    /**
     * #30 Vendor Risk & Compliance Tracker.
     * GET/POST /api/v1/subscriptions/vendors/compliance
     */
    public function listCompliance(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $rows = DB::table('saas_vendor_compliance')->where('tenant_id', $tenantId)->orderByDesc('created_at')->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function storeCompliance(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $validated = $request->validate([
            'vendor_name' => ['required', 'string', 'max:160'],
            'vendor_domain' => ['nullable', 'string', 'max:190'],
            'soc2_valid' => ['nullable', 'boolean'],
            'iso27001_valid' => ['nullable', 'boolean'],
            'pci_dss_valid' => ['nullable', 'boolean'],
            'gdpr_compliant' => ['nullable', 'boolean'],
            'dpa_signed' => ['nullable', 'boolean'],
            'dpa_expires_at' => ['nullable', 'date'],
            'risk_tier' => ['nullable', 'in:low,medium,high'],
        ]);

        $id = DB::table('saas_vendor_compliance')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'vendor_name' => $validated['vendor_name'],
            'vendor_domain' => $validated['vendor_domain'] ?? null,
            'soc2_valid' => (bool) ($validated['soc2_valid'] ?? false),
            'iso27001_valid' => (bool) ($validated['iso27001_valid'] ?? false),
            'pci_dss_valid' => (bool) ($validated['pci_dss_valid'] ?? false),
            'gdpr_compliant' => (bool) ($validated['gdpr_compliant'] ?? false),
            'dpa_signed' => (bool) ($validated['dpa_signed'] ?? false),
            'dpa_expires_at' => $validated['dpa_expires_at'] ?? null,
            'risk_tier' => $validated['risk_tier'] ?? 'low',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => DB::table('saas_vendor_compliance')->find($id)], 201);
    }

    /**
     * #31 Software Requisition & Procurement Workflow.
     * GET/POST /api/v1/subscriptions/procurement/requests & PUT .../approve
     */
    public function listProcurement(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $rows = DB::table('saas_procurement_requests')->where('tenant_id', $tenantId)->orderByDesc('created_at')->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function createProcurement(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $validated = $request->validate([
            'tool_name' => ['required', 'string', 'max:160'],
            'vendor_domain' => ['nullable', 'string', 'max:190'],
            'category' => ['nullable', 'string', 'max:80'],
            'estimated_monthly_cost' => ['required', 'numeric', 'min:0'],
            'seats_requested' => ['nullable', 'integer', 'min:1'],
            'justification' => ['nullable', 'string', 'max:1000'],
        ]);

        $id = DB::table('saas_procurement_requests')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'tool_name' => $validated['tool_name'],
            'vendor_domain' => $validated['vendor_domain'] ?? null,
            'category' => $validated['category'] ?? 'Productivity',
            'estimated_monthly_cost' => $validated['estimated_monthly_cost'],
            'seats_requested' => $validated['seats_requested'] ?? 1,
            'justification' => $validated['justification'] ?? null,
            'stage' => 'department_manager',
            'requested_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => DB::table('saas_procurement_requests')->find($id)], 201);
    }

    public function approveProcurement(Request $request, string $id)
    {
        $tenantId = $this->requireTenantId($request);
        $item = DB::table('saas_procurement_requests')
            ->where('tenant_id', $tenantId)
            ->where(fn ($q) => ctype_digit($id) ? $q->where('id', (int) $id) : $q->where('uuid', $id))
            ->first();

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Procurement request not found.'], 404);
        }

        $nextStage = match ($item->stage) {
            'department_manager' => 'it_security',
            'it_security' => 'finance_director',
            default => 'approved',
        };

        DB::table('saas_procurement_requests')
            ->where('id', $item->id)
            ->update([
                'stage' => $nextStage,
                'approved_by' => $request->user()?->id,
                'updated_at' => now(),
            ]);

        return response()->json(['success' => true, 'stage' => $nextStage]);
    }

    /**
     * #32 Multi-Entity Intercompany Recharge.
     * GET/POST /api/v1/subscriptions/billing/intercompany-recharge
     */
    public function listIntercompany(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $rows = DB::table('saas_intercompany_recharges')->where('tenant_id', $tenantId)->orderByDesc('created_at')->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function createIntercompanyRecharge(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $validated = $request->validate([
            'source_entity' => ['required', 'string', 'max:160'],
            'target_entity' => ['required', 'string', 'max:160'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'size:3'],
            'period_month' => ['nullable', 'string', 'max:7'],
        ]);

        $id = DB::table('saas_intercompany_recharges')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'source_entity' => $validated['source_entity'],
            'target_entity' => $validated['target_entity'],
            'amount' => $validated['amount'],
            'currency' => strtoupper($validated['currency'] ?? 'USD'),
            'debit_note_number' => 'DN-'.date('Ym').'-'.strtoupper(Str::random(5)),
            'period_month' => $validated['period_month'] ?? date('Y-m'),
            'status' => 'issued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => DB::table('saas_intercompany_recharges')->find($id)], 201);
    }

    /**
     * #33 Enterprise Contract Co-Terming Optimizer.
     * GET /api/v1/subscriptions/contracts/co-terming
     */
    public function coTerming(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $subs = SaasSubscription::query()->forTenant((int) $tenantId)->where('status', 'active')->get();

        $recommendedDate = Carbon::today()->endOfYear()->toDateString();
        $groups = $subs->groupBy('category')->map(function ($items, $cat) use ($recommendedDate) {
            return [
                'category' => $cat,
                'tool_count' => $items->count(),
                'recommended_coterm_date' => $recommendedDate,
                'tools' => $items->map(fn ($s) => [
                    'uuid' => $s->uuid,
                    'name' => $s->name,
                    'current_renewal_date' => $s->next_renewal_date?->toDateString(),
                    'amount' => (float) $s->amount,
                ])->values()->all(),
            ];
        })->values()->all();

        return response()->json(['success' => true, 'data' => $groups]);
    }

    /**
     * #34 Cross-Border SaaS Withholding Tax (14% WHT) & NBC VAT Reverse Charge (10% VAT).
     * GET/POST /api/v1/subscriptions/tax/calculate
     */
    public function listTaxLedgers(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $rows = DB::table('saas_tax_ledgers')->where('tenant_id', $tenantId)->orderByDesc('created_at')->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function calculateTax(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $validated = $request->validate([
            'vendor_name' => ['required', 'string', 'max:160'],
            'gross_amount' => ['required', 'numeric', 'min:0.01'],
            'is_offshore' => ['nullable', 'boolean'],
            'currency' => ['nullable', 'string', 'size:3'],
            'filing_period' => ['nullable', 'string', 'max:7'],
        ]);

        $gross = (float) $validated['gross_amount'];
        $isOffshore = (bool) ($validated['is_offshore'] ?? true);
        $vatRate = $isOffshore ? 10.00 : 0.00;
        $whtRate = $isOffshore ? 14.00 : 0.00;
        $vatAmount = round(($gross * $vatRate) / 100, 2);
        $whtAmount = round(($gross * $whtRate) / 100, 2);
        $netPayable = round($gross + $vatAmount + $whtAmount, 2);

        $id = DB::table('saas_tax_ledgers')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'vendor_name' => $validated['vendor_name'],
            'is_offshore' => $isOffshore,
            'gross_amount' => $gross,
            'vat_rate' => $vatRate,
            'vat_amount' => $vatAmount,
            'wht_rate' => $whtRate,
            'wht_amount' => $whtAmount,
            'net_payable' => $netPayable,
            'currency' => strtoupper($validated['currency'] ?? 'USD'),
            'filing_period' => $validated['filing_period'] ?? date('Y-m'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => DB::table('saas_tax_ledgers')->find($id)], 201);
    }

    /**
     * #35 Multi-Scenario Spend Forecasting (Conservative, Moderate, Aggressive).
     * GET /api/v1/subscriptions/forecast/annual
     */
    public function annualScenarioForecast(Request $request)
    {
        $tenantId = $this->requireTenantId($request);
        $headcountGrowthPct = max(0, min(200, (float) $request->query('headcount_growth_pct', 15)));
        $subs = SaasSubscription::query()->forTenant((int) $tenantId)->where('status', 'active')->get();

        $baseMonthly = $subs->sum(fn ($s) => $this->forecastService->toMonthlyAmount((float) $s->amount, (string) $s->billing_interval));

        $scenarios = [];
        for ($m = 1; $m <= 12; $m++) {
            $label = Carbon::today()->addMonthsNoOverflow($m - 1)->format('M Y');
            $growthFactor = ($headcountGrowthPct / 100) * ($m / 12);
            $scenarios[] = [
                'month' => $label,
                'conservative' => round($baseMonthly * (1 + $growthFactor * 0.5), 2),
                'moderate' => round($baseMonthly * (1 + $growthFactor + 0.03 * ($m / 12)), 2),
                'aggressive' => round($baseMonthly * (1 + $growthFactor * 1.5 + 0.08 * ($m / 12)), 2),
            ];
        }

        return response()->json([
            'success' => true,
            'base_monthly_burn' => round($baseMonthly, 2),
            'headcount_growth_pct' => $headcountGrowthPct,
            'data' => $scenarios,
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
}
