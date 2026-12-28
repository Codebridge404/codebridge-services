<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ExportTaxAuditJob;
use App\Services\ExchangeRateService;
use App\Services\TenantAuthorizationService;
use App\Support\SafeCsv;
use App\Traits\ResolvesTenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * [BD-0014] Sales Velocity, Profit Margins & Managerial Analytics Streamer.
 *
 * @ticket BD-0014
 *
 * @component operations-service
 *
 * @file codebridge-services/operations-service/app/Http/Controllers/Api/V1/ReportController.php
 *
 * @related-service App\Services\ExchangeRateService
 *
 * @entry-point GET /api/v1/reports/sales, GET /api/v1/reports/dashboard
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * 1. Aggregates gross revenue, 10% VAT, net margins, and discount costs.
 * 2. Feeds real-time executive dashboard KPIs to Next.js portal.
 * 3. Dual-currency financial reporting in USD ($) and NBC KHR (៛).
 */
class ReportController extends Controller
{
    use ResolvesTenantContext;

    public function __construct(
        protected ExchangeRateService $exchangeRateService
    ) {}

    private function assertOutletBelongsToTenant($outletId, ?string $tenantId, bool $isSuperAdminAll): void
    {
        if (empty($outletId) || $outletId === 'all' || $isSuperAdminAll) {
            return;
        }
        if (empty($tenantId)) {
            abort(403, 'Unauthorized: Tenant context required.');
        }
        $outlet = DB::table('outlets')->where('id', $outletId)->first();
        if ($outlet && $outlet->tenant_id !== null && (string) $outlet->tenant_id !== (string) $tenantId) {
            abort(403, 'Unauthorized: Outlet belongs to another organization.');
        }
    }

    /**
     * Sales & Profit Margin Financial Report API
     */
    public function sales(Request $request)
    {
        $tenantId = $this->getTenantId($request, true);
        $isSuperAdminAll = ($tenantId === 'all' && (TenantAuthorizationService::hasPlatformSuperAdminRole($request->user()) || TenantAuthorizationService::requestHasPlatformPermission($request, 'platform.reports.view')));

        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->toDateString());
        $outletId = $request->query('outlet_id');
        $this->assertOutletBelongsToTenant($outletId, $tenantId, $isSuperAdminAll);

        $salesQuery = DB::table('sales')
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->where('status', '!=', 'cancelled');

        if (! $isSuperAdminAll) {
            $salesQuery->where('tenant_id', $tenantId);
        }
        if (! empty($outletId) && $outletId !== 'all') {
            $salesQuery->where('outlet_id', $outletId);
        }

        $totalRevenue = (float) $salesQuery->sum('grand_total');
        $taxTotal = (float) $salesQuery->sum('tax_total');
        $discountTotal = (float) $salesQuery->sum('discount_total');
        $transactionCount = $salesQuery->count();
        $avgBasket = $transactionCount > 0 ? $totalRevenue / $transactionCount : 0;

        // Tender breakdowns (strictly tenant-scoped)
        $tenderQuery = DB::table('payments as p')
            ->join('sales as s', 'p.sale_id', '=', 's.id')
            ->whereDate('s.created_at', '>=', $startDate)
            ->whereDate('s.created_at', '<=', $endDate)
            ->where('p.status', 'paid')
            ->whereIn('s.status', ['completed', 'partially_refunded', 'refunded']);

        if (! $isSuperAdminAll) {
            $tenderQuery->where('s.tenant_id', $tenantId);
        }
        if (! empty($outletId) && $outletId !== 'all') {
            $tenderQuery->where('s.outlet_id', $outletId);
        }

        $cashSales = (float) (clone $tenderQuery)->where('p.tender_type', 'cash')->sum('p.amount');
        $khqrSales = (float) (clone $tenderQuery)->where('p.tender_type', 'khqr')->sum('p.amount');
        $cardSales = (float) (clone $tenderQuery)->where('p.tender_type', 'card')->sum('p.amount');

        [$refundsTotal, $refundTax] = $this->refundAmounts($startDate, $endDate, $isSuperAdminAll ? null : $tenantId, $outletId);
        $netSales = round($totalRevenue - $taxTotal - $refundsTotal + $refundTax, 2);

        // Hourly distribution across standard operating hours
        $hours = ['08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00', '20:00'];
        $hourlyMap = [];
        foreach ($hours as $h) {
            $hourlyMap[$h] = ['hour' => $h, 'orders' => 0, 'sales' => 0.0];
        }

        $salesList = (clone $salesQuery)->select('id', 'grand_total', 'created_at')->get();
        foreach ($salesList as $sale) {
            $hourStr = date('H:00', strtotime($sale->created_at));
            if (isset($hourlyMap[$hourStr])) {
                $hourlyMap[$hourStr]['orders'] += 1;
                $hourlyMap[$hourStr]['sales'] += (float) $sale->grand_total;
            }
        }
        $hourlySales = array_values($hourlyMap);

        // Cashier performance (strictly tenant-scoped)
        $cashierQuery = DB::table('sales as s')
            ->leftJoin('users as u', 's.user_id', '=', 'u.id')
            ->whereDate('s.created_at', '>=', $startDate)
            ->whereDate('s.created_at', '<=', $endDate)
            ->where('s.status', '!=', 'cancelled');

        if (! $isSuperAdminAll) {
            $cashierQuery->where('s.tenant_id', $tenantId);
        }
        if (! empty($outletId) && $outletId !== 'all') {
            $cashierQuery->where('s.outlet_id', $outletId);
        }

        $cashierPerformance = $cashierQuery
            ->select(
                'u.id',
                DB::raw("COALESCE(u.name, 'Cashier') as name"),
                DB::raw("COALESCE(u.role, 'Cashier') as role"),
                DB::raw('COUNT(s.id) as orders'),
                DB::raw('SUM(s.grand_total) as revenue')
            )
            ->groupBy('u.id', 'u.name', 'u.role')
            ->orderByDesc('revenue')
            ->limit(10)
            ->get();

        // Category performance (strictly tenant-scoped)
        $catQuery = DB::table('sale_lines as sl')
            ->join('sales as s', 'sl.sale_id', '=', 's.id')
            ->join('products as p', 'sl.product_id', '=', 'p.id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->whereDate('s.created_at', '>=', $startDate)
            ->whereDate('s.created_at', '<=', $endDate)
            ->where('s.status', '!=', 'cancelled');

        if (! $isSuperAdminAll) {
            $catQuery->where('s.tenant_id', $tenantId);
        }
        if (! empty($outletId) && $outletId !== 'all') {
            $catQuery->where('s.outlet_id', $outletId);
        }

        $categoryPerformance = $catQuery
            ->select(
                DB::raw("COALESCE(c.name, 'General Goods') as name"),
                DB::raw('SUM(sl.quantity) as orders'),
                DB::raw('SUM(sl.subtotal) as revenue')
            )
            ->groupBy('c.name')
            ->orderByDesc('revenue')
            ->limit(6)
            ->get();

        $totalCatRevenue = $categoryPerformance->sum('revenue') ?: 1;
        $categoryPerformance = $categoryPerformance->map(function ($cat) use ($totalCatRevenue) {
            $cat->share = round(((float) $cat->revenue / $totalCatRevenue) * 100, 1);

            return $cat;
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => ['start' => $startDate, 'end' => $endDate],
                'summary' => [
                    'total_sales' => $totalRevenue,
                    'net_sales' => $netSales,
                    'tax_total' => $taxTotal,
                    'discount_total' => $discountTotal,
                    'refunds_total' => $refundsTotal,
                    'total_transactions' => $transactionCount,
                    'average_ticket' => round($avgBasket, 2),
                    'cash_sales' => $cashSales,
                    'khqr_sales' => $khqrSales,
                    'card_sales' => $cardSales,
                ],
                'hourly_sales' => $hourlySales,
                'cashier_performance' => $cashierPerformance,
                'category_performance' => $categoryPerformance,
            ],
        ]);
    }

    /**
     * Cashier Shift Summary & Cash Drawer Variance Report
     */
    public function shifts(Request $request)
    {
        $tenantId = $this->getTenantId($request, true);
        $isSuperAdminAll = ($tenantId === 'all' && (TenantAuthorizationService::hasPlatformSuperAdminRole($request->user()) || TenantAuthorizationService::requestHasPlatformPermission($request, 'platform.reports.view')));
        $perPage = min(100, max(1, (int) $request->query('per_page', 30)));

        $query = DB::table('shifts as s')
            ->leftJoin('users as u', 's.user_id', '=', 'u.id')
            ->leftJoin('outlets as o', 's.outlet_id', '=', 'o.id')
            ->select('s.*', 'u.name as cashier_name', 'o.name as outlet_name');

        if (! $isSuperAdminAll) {
            $query->where('s.tenant_id', $tenantId);
        }

        $summary = (clone $query)->select([])->selectRaw(
            'SUM(s.opening_float) as opening, SUM(s.expected_cash) as expected, SUM(s.counted_cash) as counted, SUM(s.cash_variance) as variance'
        )->first();
        $paginator = $query->orderBy('s.created_at', 'desc')->paginate($perPage);
        $shifts = collect($paginator->items());

        $totalShifts = $paginator->total();
        $totalOpeningFloat = (float) $summary->opening;
        $totalExpectedCash = (float) $summary->expected;
        $totalActualCash = (float) $summary->counted;
        $totalVariance = (float) $summary->variance;

        return response()->json([
            'status' => 'success',
            'data' => [
                'summary' => [
                    'total_shifts' => $totalShifts,
                    'total_opening_float' => $totalOpeningFloat,
                    'total_expected_cash' => $totalExpectedCash,
                    'total_actual_cash' => $totalActualCash,
                    'net_variance' => $totalVariance,
                ],
                'shifts' => $shifts->values(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * Tax & VAT Settlement Summary Report
     */
    public function tax(Request $request)
    {
        $tenantId = $this->getTenantId($request, true);
        $isSuperAdminAll = ($tenantId === 'all' && (TenantAuthorizationService::hasPlatformSuperAdminRole($request->user()) || TenantAuthorizationService::requestHasPlatformPermission($request, 'platform.reports.view')));

        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->toDateString());

        [$taxableSales, $vatCollected, $grandTotalUsd] = $this->taxAmounts($startDate, $endDate, $isSuperAdminAll ? null : $tenantId);
        $activeRate = $this->exchangeRateService->getActiveRate('USD', 'KHR', $isSuperAdminAll ? null : $tenantId);
        $khrEquivalent = round($grandTotalUsd * $activeRate);
        $vatKhrEquivalent = round($vatCollected * $activeRate);

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => ['start' => $startDate, 'end' => $endDate],
                'taxable_sales_usd' => $taxableSales,
                'vat_collected_usd' => $vatCollected,
                'grand_total_usd' => $grandTotalUsd,
                'vat_rate' => '10%',
                'grand_total_khr' => $khrEquivalent,
                'vat_collected_khr' => $vatKhrEquivalent,
                'exchange_rate' => '1 USD = '.number_format($activeRate).' KHR',
            ],
        ]);
    }

    /**
     * Export Reports to Downloadable CSV File Stream
     */
    public function export(Request $request)
    {
        $tenantId = $this->getTenantId($request, true);
        $isSuperAdminAll = ($tenantId === 'all' && (TenantAuthorizationService::hasPlatformSuperAdminRole($request->user()) || TenantAuthorizationService::requestHasPlatformPermission($request, 'platform.reports.view')));

        $range = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $start = $range['start_date'] ?? now()->startOfMonth()->toDateString();
        $end = $range['end_date'] ?? now()->toDateString();
        abort_if($start > $end, 422, 'The report start date must precede its end date.');
        $type = $request->query('type', 'sales');
        $filename = 'pos_report_'.preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $type).'_'.date('Ymd_His').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function () use ($type, $tenantId, $isSuperAdminAll, $start, $end) {
            $file = fopen('php://output', 'w');

            if ($type === 'sales') {
                SafeCsv::write($file, ['Sale ID', 'Receipt Number', 'Grand Total ($)', 'Tax ($)', 'Status', 'Date']);
                DB::table('sales')->whereDate('created_at', '>=', $start)->whereDate('created_at', '<=', $end)
                    ->when(! $isSuperAdminAll, fn ($q) => $q->where('tenant_id', $tenantId))
                    ->orderBy('created_at', 'desc')
                    ->limit(500)
                    ->get()
                    ->each(function ($s) use ($file) {
                        SafeCsv::write($file, [$s->id, $s->receipt_number, $s->grand_total, $s->tax_total ?? 0, $s->status, $s->created_at]);
                    });
            } elseif ($type === 'shifts') {
                SafeCsv::write($file, ['Shift ID', 'Cashier ID', 'Opening Float ($)', 'Expected Cash ($)', 'Actual Cash ($)', 'Variance ($)', 'Status']);
                DB::table('shifts')->whereDate('opened_at', '>=', $start)->whereDate('opened_at', '<=', $end)
                    ->when(! $isSuperAdminAll, fn ($q) => $q->where('tenant_id', $tenantId))
                    ->orderBy('created_at', 'desc')
                    ->limit(500)
                    ->get()
                    ->each(function ($sh) use ($file) {
                        SafeCsv::write($file, [$sh->id, $sh->user_id, $sh->opening_float, $sh->expected_cash, $sh->counted_cash ?? 0, $sh->cash_variance ?? 0, $sh->status]);
                    });
            } else {
                $rate = $this->exchangeRateService->getActiveRate('USD', 'KHR', $isSuperAdminAll ? null : $tenantId) ?: 4100;
                [$taxable, $vat, $grand] = $this->taxAmounts($start, $end, $isSuperAdminAll ? null : $tenantId);
                SafeCsv::write($file, ['Report Date', 'Taxable Sales ($)', 'VAT ($)', 'Total USD ($)', 'Total KHR (៛)']);
                SafeCsv::write($file, ["$start to $end", $taxable, $vat, $grand, round($grand * $rate)]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * [BD-0012] Comprehensive Sales Tax / VAT Audit Export Report (GDT Cambodia Compliant).
     * GET /api/v1/reports/tax-audit
     */
    private function refundAmounts(string $start, string $end, ?string $tenantId, mixed $outletId = null): array
    {
        $refunds = DB::table('refunds as r')->join('sales as s', 'r.sale_id', '=', 's.id')
            ->whereDate('r.created_at', '>=', $start)->whereDate('r.created_at', '<=', $end)
            ->when($tenantId !== null, fn ($query) => $query->where('r.tenant_id', $tenantId))
            ->when($outletId && $outletId !== 'all', fn ($query) => $query->where('s.outlet_id', $outletId))
            ->selectRaw('COALESCE(SUM(r.amount), 0) as gross, COALESCE(SUM(r.amount * s.tax_total / NULLIF(s.grand_total, 0)), 0) as tax')->first();

        return [(float) $refunds->gross, round((float) $refunds->tax, 2)];
    }

    private function taxAmounts(string $start, string $end, ?string $tenantId): array
    {
        $sales = DB::table('sales')->whereDate('created_at', '>=', $start)->whereDate('created_at', '<=', $end)
            ->whereIn('status', ['completed', 'partially_refunded', 'refunded'])
            ->where(fn ($query) => $query->whereNull('split_status')->orWhere('split_status', '!=', 'split_parent'))
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->selectRaw('COALESCE(SUM(grand_total), 0) as gross, COALESCE(SUM(tax_total), 0) as tax')->first();
        [$refundGross, $refundTax] = $this->refundAmounts($start, $end, $tenantId);
        $gross = round((float) $sales->gross - $refundGross, 2);
        $tax = round((float) $sales->tax - $refundTax, 2);

        return [round($gross - $tax, 2), $tax, $gross];
    }

    public function taxAudit(Request $request)
    {
        $tenantId = $this->getTenantId($request, true);
        $isSuperAdminAll = ($tenantId === 'all' && (TenantAuthorizationService::hasPlatformSuperAdminRole($request->user()) || TenantAuthorizationService::requestHasPlatformPermission($request, 'platform.reports.view')));

        $startDate = $request->query('from_date', $request->query('start_date', now()->startOfMonth()->toDateString()));
        $endDate = $request->query('to_date', $request->query('end_date', now()->toDateString()));
        $outletId = $request->query('outlet_id');
        $this->assertOutletBelongsToTenant($outletId, $tenantId, $isSuperAdminAll);
        $format = strtolower((string) $request->query('format', 'json'));

        $query = DB::table('sales as s')
            ->leftJoin('outlets as o', 's.outlet_id', '=', 'o.id')
            ->whereDate('s.created_at', '>=', $startDate)
            ->whereDate('s.created_at', '<=', $endDate)
            ->where('s.status', '!=', 'cancelled');

        if (! $isSuperAdminAll) {
            $query->where('s.tenant_id', $tenantId);
        }

        if (! empty($outletId) && $outletId !== 'all') {
            $query->where('s.outlet_id', $outletId);
        }

        $rate = $this->exchangeRateService->getActiveRate('USD', 'KHR', $isSuperAdminAll ? null : $tenantId);
        if (! $rate || $rate <= 0) {
            $rate = 4100;
        }

        $sales = $query->select(
            's.id',
            's.receipt_number',
            's.created_at',
            's.subtotal',
            's.tax_total',
            's.discount_total',
            's.grand_total',
            's.customer_name',
            's.status',
            'o.name as outlet_name',
            'o.code as outlet_code'
        )->orderBy('s.created_at', 'asc')->get();

        $scope = $isSuperAdminAll ? null : $tenantId;
        [$refundGross, $refundTax] = $this->refundAmounts($startDate, $endDate, $scope, $outletId);
        $grossSalesUsd = round((float) $sales->sum('grand_total') - $refundGross, 2);
        $vatCollectedUsd = round((float) $sales->sum('tax_total') - $refundTax, 2);
        $taxableSalesUsd = round($grossSalesUsd - $vatCollectedUsd, 2);
        $discountTotalUsd = (float) $sales->sum('discount_total');
        $exemptSalesUsd = 0.00;

        $grossSalesKhr = round($grossSalesUsd * $rate);
        $taxableSalesKhr = round($taxableSalesUsd * $rate);
        $vatCollectedKhr = round($vatCollectedUsd * $rate);

        if ($format === 'csv') {
            $filename = "gdt_vat_audit_report_{$startDate}_{$endDate}.csv";
            $headers = [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ];

            $callback = function () use ($sales, $rate, $startDate, $endDate, $grossSalesUsd, $taxableSalesUsd, $vatCollectedUsd, $refundGross, $refundTax, $grossSalesKhr, $taxableSalesKhr, $vatCollectedKhr) {
                $file = fopen('php://output', 'w');
                // UTF-8 BOM for Excel compatibility
                fwrite($file, "\xEF\xBB\xBF");

                // Cambodia GDT Header
                SafeCsv::write($file, ['KINGDOM OF CAMBODIA - GENERAL DEPARTMENT OF TAXATION (GDT)']);
                SafeCsv::write($file, ['MONTHLY VALUE ADDED TAX (VAT) SALES JOURNAL AUDIT']);
                SafeCsv::write($file, ['Audit Period', "{$startDate} to {$endDate}", 'Official Exchange Rate', "1 USD = {$rate} KHR"]);
                SafeCsv::write($file, []);

                // Column Headers
                SafeCsv::write($file, [
                    'Line #',
                    'Invoice / Receipt No',
                    'Date & Time',
                    'Outlet Branch',
                    'Customer Name',
                    'Taxable Amount (USD)',
                    'VAT 10% (USD)',
                    'Grand Total (USD)',
                    'Taxable Amount (KHR)',
                    'VAT 10% (KHR)',
                    'Grand Total (KHR)',
                    'Status',
                ]);

                $i = 1;
                foreach ($sales as $s) {
                    $taxable = (float) $s->subtotal;
                    $vat = (float) $s->tax_total;
                    $total = (float) $s->grand_total;

                    SafeCsv::write($file, [
                        $i++,
                        $s->receipt_number,
                        $s->created_at,
                        $s->outlet_name ?? 'Main Outlet',
                        $s->customer_name ?? 'Walk-in Customer',
                        number_format($taxable, 2, '.', ''),
                        number_format($vat, 2, '.', ''),
                        number_format($total, 2, '.', ''),
                        round($taxable * $rate),
                        round($vat * $rate),
                        round($total * $rate),
                        $s->status,
                    ]);
                }

                // Summary footer
                SafeCsv::write($file, []);
                SafeCsv::write($file, [
                    'TOTAL SUMMARY',
                    '',
                    '',
                    '',
                    '',
                    number_format($taxableSalesUsd, 2, '.', ''),
                    number_format($vatCollectedUsd, 2, '.', ''),
                    number_format($grossSalesUsd, 2, '.', ''),
                    $taxableSalesKhr,
                    $vatCollectedKhr,
                    $grossSalesKhr,
                    'AUDIT VERIFIED',
                ]);

                SafeCsv::write($file, ['Refunds deducted (USD)', $refundGross, 'VAT credited (USD)', $refundTax]);
                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'jurisdiction' => 'General Department of Taxation (GDT Cambodia)',
                'regulation' => 'Prakas on VAT Invoicing & Monthly Filing Compliant',
                'period' => [
                    'from' => $startDate,
                    'to' => $endDate,
                ],
                'currency' => [
                    'primary' => 'USD',
                    'secondary' => 'KHR',
                    'active_rate' => $rate,
                    'rate_display' => '1 USD = '.number_format($rate).' KHR',
                ],
                'summary' => [
                    'invoice_count' => $sales->count(),
                    'gross_sales_usd' => $grossSalesUsd,
                    'taxable_sales_usd' => $taxableSalesUsd,
                    'vat_output_usd' => $vatCollectedUsd,
                    'refund_total_usd' => $refundGross,
                    'refunded_vat_usd' => $refundTax,
                    'exempt_sales_usd' => $exemptSalesUsd,
                    'discount_total_usd' => $discountTotalUsd,
                    'gross_sales_khr' => $grossSalesKhr,
                    'taxable_sales_khr' => $taxableSalesKhr,
                    'vat_output_khr' => $vatCollectedKhr,
                    'effective_vat_rate' => '10%',
                ],
                'invoices' => $sales->map(function ($s) use ($rate) {
                    $taxable = (float) $s->subtotal;
                    $vat = (float) $s->tax_total;
                    $total = (float) $s->grand_total;

                    return [
                        'sale_id' => $s->id,
                        'receipt_number' => $s->receipt_number,
                        'issued_at' => $s->created_at,
                        'outlet_name' => $s->outlet_name ?? 'Main Outlet',
                        'customer_name' => $s->customer_name ?? 'Walk-in Customer',
                        'taxable_usd' => $taxable,
                        'vat_usd' => $vat,
                        'total_usd' => $total,
                        'taxable_khr' => round($taxable * $rate),
                        'vat_khr' => round($vat * $rate),
                        'total_khr' => round($total * $rate),
                        'status' => $s->status,
                    ];
                }),
            ],
        ]);
    }

    /**
     * [BD-0017] Dispatch Heavy Tax & Sales Audit Export to Background Worker Queue.
     * POST /api/v1/reports/tax-audit/async
     */
    public function queueTaxAudit(Request $request)
    {
        $tenantId = $this->getTenantId($request, true);
        $isSuperAdminAll = ($tenantId === 'all' && (TenantAuthorizationService::hasPlatformSuperAdminRole($request->user()) || TenantAuthorizationService::requestHasPlatformPermission($request, 'platform.reports.view')));

        $startDate = $request->input('from_date', $request->input('start_date', now()->startOfMonth()->toDateString()));
        $endDate = $request->input('to_date', $request->input('end_date', now()->toDateString()));
        $outletId = $request->input('outlet_id');
        $this->assertOutletBelongsToTenant($outletId, $tenantId, $isSuperAdminAll);

        $user = $request->user();
        $userId = $user ? (string) $user->id : null;
        $ownerTenantId = $tenantId === 'all' ? null : $tenantId;

        $exportId = 'EXP-'.strtoupper(Str::random(12));

        Cache::put("export_status_{$exportId}", [
            'status' => 'queued',
            'progress' => 0,
            'export_id' => $exportId,
            'tenant_id' => $ownerTenantId,
            'queued_at' => now()->toIso8601String(),
            'period' => ['from' => $startDate, 'to' => $endDate],
        ], 3600);

        // Dispatch to background queue worker
        ExportTaxAuditJob::dispatch(
            $exportId,
            $startDate,
            $endDate,
            $outletId,
            $tenantId,
            $userId
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Heavy export successfully dispatched to dedicated background worker queue.',
            'data' => [
                'export_id' => $exportId,
                'status' => 'queued',
                'poll_url' => "/api/v1/reports/export-status/{$exportId}",
                'download_url' => "/api/v1/reports/export-download/{$exportId}",
            ],
        ], 202);
    }

    /**
     * Check status and progress of an asynchronous export job.
     * GET /api/v1/reports/export-status/{id}
     */
    public function getExportStatus(Request $request, $id)
    {
        $this->getTenantId($request, true);

        if (! preg_match('/^EXP-[A-Z0-9]{12}$/', (string) $id)) {
            return response()->json(['status' => 'error', 'message' => 'Export job not found or expired.'], 404);
        }

        $status = Cache::get("export_status_{$id}");
        if (! $status) {
            return response()->json([
                'status' => 'error',
                'message' => 'Export job not found or expired.',
            ], 404);
        }

        $this->authorizeTenantResource($status['tenant_id'] ?? null, $request, 'Export');

        return response()->json([
            'status' => 'success',
            'data' => $status,
        ]);
    }

    /**
     * Download completed export file.
     * GET /api/v1/reports/export-download/{id}
     */
    public function downloadExport(Request $request, $id)
    {
        $this->getTenantId($request, true);

        if (! preg_match('/^EXP-[A-Z0-9]{12}$/', (string) $id)) {
            return response()->json(['status' => 'error', 'message' => 'Export file not ready or does not exist.'], 404);
        }

        $status = Cache::get("export_status_{$id}");
        if (! $status) {
            return response()->json(['status' => 'error', 'message' => 'Export file not ready or does not exist.'], 404);
        }

        $this->authorizeTenantResource($status['tenant_id'] ?? null, $request, 'Export');

        $filename = "gdt_vat_audit_export_{$id}.csv";
        $filePath = storage_path("app/exports/{$filename}");

        if (! file_exists($filePath)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Export file not ready or does not exist.',
            ], 404);
        }

        return response()->download($filePath, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
