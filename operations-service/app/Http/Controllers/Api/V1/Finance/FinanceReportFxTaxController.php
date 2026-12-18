<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Financial-Phase-3, BE-81, BE-88, BE-89 - Statements (#9), FX Revaluation (#11), Cambodian GDT Tax Reports (#21)
 */

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceLedgerService;
use App\Support\SafeCsv;
use App\Traits\ResolvesTenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinanceReportFxTaxController extends Controller
{
    use ResolvesTenantContext;

    private function requireScopedTenant(Request $request): string
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for accounting operations.');

        return (string) $tid;
    }

    /**
     * Build a SQLite/PostgreSQL-compatible CASE expression that converts a journal line
     * amount into the tenant's base currency (USD <-> KHR) using the journal's exchange_rate
     * with fallback to the configured finance_settings exchange_rate_khr.
     */
    private function fxAmountSql(string $column, string $baseCurrency): string
    {
        if ($baseCurrency === 'USD') {
            return "CASE WHEN UPPER(COALESCE(j.currency, 'USD')) = 'KHR' THEN ({$column} * 1.0) / COALESCE(NULLIF(j.exchange_rate, 0), ?) ELSE {$column} END";
        }
        if ($baseCurrency === 'KHR') {
            return "CASE WHEN UPPER(COALESCE(j.currency, 'KHR')) = 'USD' THEN ({$column} * 1.0) * COALESCE(NULLIF(j.exchange_rate, 0), ?) ELSE {$column} END";
        }

        return $column;
    }

    /**
     * Resolve tenant base currency and positive fallback KHR/USD exchange rate.
     *
     * @return array{0:string, 1:float}
     */
    private function fxContext(string $tenantId): array
    {
        $settings = FinanceLedgerService::ensureDefaultSettings($tenantId);
        $baseCurrency = strtoupper((string) ($settings->base_currency ?: 'USD'));
        $defaultRate = (float) ($settings->exchange_rate_khr ?: 4100.0);
        if ($defaultRate <= 0) {
            $defaultRate = 4100.0;
        }

        return [$baseCurrency, $defaultRate];
    }

    /**
     * Aggregate posted journal lines per COA account in the tenant's base currency.
     * Includes 'reversed' journals because their paired reversing entry is stored as 'posted',
     * so original + reversal cleanly net to zero while preserving the full audit trail.
     */
    private function postedAccountTotals(string $tenantId, ?string $from, ?string $to, ?int $outletId)
    {
        [$baseCurrency, $defaultRate] = $this->fxContext($tenantId);
        $debitExpr = $this->fxAmountSql('l.debit', $baseCurrency);
        $creditExpr = $this->fxAmountSql('l.credit', $baseCurrency);
        $bindings = in_array($baseCurrency, ['USD', 'KHR'], true) ? [$defaultRate, $defaultRate] : [];

        return DB::table('finance_accounts as a')
            ->leftJoin('finance_journal_lines as l', function ($join) use ($tenantId, $outletId) {
                $join->on('a.id', '=', 'l.account_id')
                    ->where('l.tenant_id', '=', (int) $tenantId);
                if ($outletId) {
                    $join->where('l.outlet_id', '=', $outletId);
                }
            })
            ->leftJoin('finance_journals as j', function ($join) use ($tenantId, $from, $to) {
                $join->on('l.journal_id', '=', 'j.id')
                    ->where('j.tenant_id', '=', (int) $tenantId)
                    ->whereIn('j.status', ['posted', 'reversed']);
                if ($from) {
                    $join->where('j.entry_date', '>=', $from);
                }
                if ($to) {
                    $join->where('j.entry_date', '<=', $to);
                }
            })
            ->where('a.tenant_id', (int) $tenantId)
            ->groupBy('a.id', 'a.code', 'a.name', 'a.name_km', 'a.type', 'a.normal_balance')
            ->selectRaw(
                "a.id, a.code, a.name, a.name_km, a.type, a.normal_balance,
                SUM(CASE WHEN j.id IS NOT NULL THEN ({$debitExpr}) ELSE 0 END) as total_debit,
                SUM(CASE WHEN j.id IS NOT NULL THEN ({$creditExpr}) ELSE 0 END) as total_credit",
                $bindings
            )
            ->orderBy('a.code')
            ->get()
            ->map(function ($r) {
                $d = round((float) $r->total_debit, 2);
                $c = round((float) $r->total_credit, 2);
                $r->total_debit = $d;
                $r->total_credit = $c;
                $r->balance = $r->normal_balance === 'debit' ? round($d - $c, 2) : round($c - $d, 2);
                $r->signed_balance = in_array($r->type, ['asset', 'expense'], true) ? round($d - $c, 2) : round($c - $d, 2);

                return $r;
            });
    }

    public function trialBalance(Request $request): JsonResponse|StreamedResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'outlet_id' => ['nullable', 'integer'],
        ]);
        $from = ! empty($validated['from']) ? Carbon::parse($validated['from'])->toDateString() : null;
        $to = ! empty($validated['to']) ? Carbon::parse($validated['to'])->toDateString() : null;
        $outletId = ! empty($validated['outlet_id']) ? (int) $validated['outlet_id'] : null;

        $rows = $this->postedAccountTotals($tenantId, $from, $to, $outletId);
        $totalDebit = round($rows->sum('total_debit'), 2);
        $totalCredit = round($rows->sum('total_credit'), 2);

        if ($request->query('format') === 'csv') {
            return $this->streamCsv('trial-balance.csv', ['Code', 'Account', 'Type', 'Debit', 'Credit', 'Balance'], $rows->map(fn ($r) => [
                $r->code, $r->name, $r->type, number_format($r->total_debit, 2, '.', ''), number_format($r->total_credit, 2, '.', ''), number_format($r->balance, 2, '.', ''),
            ])->all());
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'rows' => $rows->values(),
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'is_balanced' => $totalDebit === $totalCredit,
            ],
        ]);
    }

    public function pnl(Request $request): JsonResponse|StreamedResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'outlet_id' => ['nullable', 'integer'],
        ]);
        $from = ! empty($validated['from']) ? Carbon::parse($validated['from'])->toDateString() : now()->startOfMonth()->toDateString();
        $to = ! empty($validated['to']) ? Carbon::parse($validated['to'])->toDateString() : now()->toDateString();
        $outletId = ! empty($validated['outlet_id']) ? (int) $validated['outlet_id'] : null;

        $rows = $this->postedAccountTotals($tenantId, $from, $to, $outletId);
        $revenue = $rows->where('type', 'revenue')->values();
        $expenses = $rows->where('type', 'expense')->values();
        $totalRevenue = round($revenue->sum('signed_balance'), 2);
        $totalExpenses = round($expenses->sum('signed_balance'), 2);
        $netIncome = round($totalRevenue - $totalExpenses, 2);

        if ($request->query('format') === 'csv') {
            $csvRows = [];
            foreach ($revenue as $r) {
                $csvRows[] = ['Revenue', $r->code, $r->name, number_format($r->balance, 2, '.', '')];
            }
            foreach ($expenses as $e) {
                $csvRows[] = ['Expense', $e->code, $e->name, number_format($e->balance, 2, '.', '')];
            }
            $csvRows[] = ['Summary', '', 'Net Income', number_format($netIncome, 2, '.', '')];

            return $this->streamCsv("pnl-{$from}-to-{$to}.csv", ['Section', 'Code', 'Account', 'Amount'], $csvRows);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'from' => $from,
                'to' => $to,
                'revenue' => $revenue,
                'expenses' => $expenses,
                'total_revenue' => $totalRevenue,
                'total_expenses' => $totalExpenses,
                'net_income' => $netIncome,
            ],
        ]);
    }

    public function balanceSheet(Request $request): JsonResponse|StreamedResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
            'outlet_id' => ['nullable', 'integer'],
        ]);
        $asOf = ! empty($validated['as_of']) ? Carbon::parse($validated['as_of'])->toDateString() : now()->toDateString();
        $outletId = ! empty($validated['outlet_id']) ? (int) $validated['outlet_id'] : null;

        $rows = $this->postedAccountTotals($tenantId, null, $asOf, $outletId);
        $assets = $rows->where('type', 'asset')->values();
        $liabilities = $rows->where('type', 'liability')->values();
        $equity = $rows->where('type', 'equity')->values();
        $netIncome = round($rows->where('type', 'revenue')->sum('signed_balance') - $rows->where('type', 'expense')->sum('signed_balance'), 2);

        $totalAssets = round($assets->sum('signed_balance'), 2);
        $totalLiabilities = round($liabilities->sum('signed_balance'), 2);
        $totalEquity = round($equity->sum('signed_balance') + $netIncome, 2);

        if ($request->query('format') === 'csv') {
            $csvRows = [];
            foreach ($assets as $a) {
                $csvRows[] = ['Asset', $a->code, $a->name, number_format($a->balance, 2, '.', '')];
            }
            foreach ($liabilities as $l) {
                $csvRows[] = ['Liability', $l->code, $l->name, number_format($l->balance, 2, '.', '')];
            }
            foreach ($equity as $eq) {
                $csvRows[] = ['Equity', $eq->code, $eq->name, number_format($eq->balance, 2, '.', '')];
            }
            $csvRows[] = ['Equity', '3999', 'Current Period Net Income', number_format($netIncome, 2, '.', '')];

            return $this->streamCsv("balance-sheet-{$asOf}.csv", ['Section', 'Code', 'Account', 'Balance'], $csvRows);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'as_of' => $asOf,
                'assets' => $assets,
                'liabilities' => $liabilities,
                'equity' => $equity,
                'current_net_income' => $netIncome,
                'total_assets' => $totalAssets,
                'total_liabilities' => $totalLiabilities,
                'total_equity' => $totalEquity,
                'is_balanced' => $totalAssets === round($totalLiabilities + $totalEquity, 2),
            ],
        ]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $from = ! empty($validated['from']) ? Carbon::parse($validated['from'])->toDateString() : now()->startOfMonth()->toDateString();
        $to = ! empty($validated['to']) ? Carbon::parse($validated['to'])->toDateString() : now()->toDateString();

        [$baseCurrency, $defaultRate] = $this->fxContext($tenantId);
        $debitExpr = $this->fxAmountSql('l.debit', $baseCurrency);
        $creditExpr = $this->fxAmountSql('l.credit', $baseCurrency);
        $bindings = in_array($baseCurrency, ['USD', 'KHR'], true) ? [$defaultRate, $defaultRate] : [];

        $cashMovements = DB::table('finance_journal_lines as l')
            ->join('finance_journals as j', 'l.journal_id', '=', 'j.id')
            ->join('finance_accounts as a', 'l.account_id', '=', 'a.id')
            ->where('l.tenant_id', (int) $tenantId)
            ->where('j.tenant_id', (int) $tenantId)
            ->where('a.tenant_id', (int) $tenantId)
            ->whereIn('j.status', ['posted', 'reversed'])
            ->whereIn('a.code', ['1010', '1020'])
            ->whereBetween('j.entry_date', [$from, $to])
            ->selectRaw("j.source_type, SUM({$debitExpr}) as inflow, SUM({$creditExpr}) as outflow", $bindings)
            ->groupBy('j.source_type')
            ->get();

        $totalIn = round($cashMovements->sum('inflow'), 2);
        $totalOut = round($cashMovements->sum('outflow'), 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'from' => $from,
                'to' => $to,
                'by_source' => $cashMovements,
                'total_inflow' => $totalIn,
                'total_outflow' => $totalOut,
                'net_cash_change' => round($totalIn - $totalOut, 2),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // #11 Multi-Currency FX Revaluation
    // -------------------------------------------------------------------------

    public function revalueFx(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'new_rate_khr' => ['required', 'numeric', 'min:100'],
            'entry_date' => ['required', 'date'],
            'khr_balance_amount' => ['required', 'numeric'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $actor = $request->user();
        $newRate = (float) $validated['new_rate_khr'];
        $khrAmt = (float) $validated['khr_balance_amount'];
        $entryDate = Carbon::parse($validated['entry_date'])->toDateString();

        $result = DB::transaction(function () use ($tenantId, $validated, $newRate, $khrAmt, $entryDate, $actor) {
            FinanceLedgerService::ensureDefaultSettings($tenantId);
            $settings = DB::table('finance_settings')
                ->where('tenant_id', (int) $tenantId)
                ->lockForUpdate()
                ->first();

            $oldRate = (float) ($settings->exchange_rate_khr ?: 4100);
            $oldUsd = round($khrAmt / $oldRate, 2);
            $newUsd = round($khrAmt / $newRate, 2);
            $diff = round($newUsd - $oldUsd, 2);

            if ($diff === 0.0) {
                return [
                    'old_rate' => $oldRate,
                    'new_rate' => $newRate,
                    'variance_usd' => 0.0,
                    'journal' => null,
                ];
            }

            $bankAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '1020');
            $gainAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '4200');
            $lossAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '6500');
            $abs = abs($diff);
            $lines = $diff > 0
                ? [
                    ['account_id' => $bankAcc, 'debit' => $abs, 'credit' => 0, 'description' => "FX gain ({$oldRate} -> {$newRate})"],
                    ['account_id' => $gainAcc, 'debit' => 0, 'credit' => $abs, 'description' => 'Unrealized FX Gain'],
                ]
                : [
                    ['account_id' => $lossAcc, 'debit' => $abs, 'credit' => 0, 'description' => 'Unrealized FX Loss'],
                    ['account_id' => $bankAcc, 'debit' => 0, 'credit' => $abs, 'description' => "FX loss ({$oldRate} -> {$newRate})"],
                ];

            DB::table('finance_settings')->where('tenant_id', (int) $tenantId)->update([
                'exchange_rate_khr' => $newRate,
                'updated_at' => now(),
            ]);

            $journal = FinanceLedgerService::createJournal($tenantId, [
                'entry_date' => $entryDate,
                'reference' => 'FX-REVAL',
                'description' => (! empty($validated['notes']) ? $validated['notes'] : "FX Revaluation USD/KHR {$oldRate} -> {$newRate}"),
                'exchange_rate' => $newRate,
                'source_type' => 'fx_revaluation',
            ], $lines, true, $actor?->id, $actor?->name);

            return [
                'old_rate' => $oldRate,
                'new_rate' => $newRate,
                'variance_usd' => $diff,
                'journal' => $journal,
            ];
        });

        if ($result['journal'] === null) {
            return response()->json(['status' => 'success', 'message' => 'No FX revaluation variance at the selected rate.', 'variance_usd' => 0]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ], 201);
    }

    // -------------------------------------------------------------------------
    // #21 Cambodian GDT Monthly Tax Report (VAT, PToI, WHT)
    // -------------------------------------------------------------------------

    private function buildGdtTaxData(string $tenantId, string $period): array
    {
        $start = Carbon::createFromFormat('!Y-m', $period)->startOfMonth()->toDateString();
        $end = Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->toDateString();
        $settings = FinanceLedgerService::ensureDefaultSettings($tenantId);
        $rows = $this->postedAccountTotals($tenantId, $start, $end, null);

        $taxableSales = round($rows->whereIn('code', ['4000', '4100'])->sum('balance'), 2);
        $outputVat = round((float) ($rows->firstWhere('code', '2100')->balance ?? 0), 2);
        $inputVat = round((float) ($rows->firstWhere('code', '1300')->balance ?? 0), 2);
        $netVatPayable = round($outputVat - $inputVat, 2);
        $ptoiRate = (float) ($settings->ptoi_rate ?? 1.0);
        $ptoiPayable = round($taxableSales * ($ptoiRate / 100), 2);
        $whtPayable = round((float) ($rows->firstWhere('code', '2110')->balance ?? 0), 2);
        $rateKhr = (float) ($settings->exchange_rate_khr ?? 4100);

        return [
            'period' => $period,
            'from' => $start,
            'to' => $end,
            'exchange_rate_khr' => $rateKhr,
            'vat_rate' => (float) ($settings->vat_rate ?? 10.0),
            'ptoi_rate' => $ptoiRate,
            'taxable_sales_usd' => $taxableSales,
            'output_vat_usd' => $outputVat,
            'input_vat_usd' => $inputVat,
            'net_vat_payable_usd' => $netVatPayable,
            'ptoi_payable_usd' => $ptoiPayable,
            'wht_salary_tax_usd' => $whtPayable,
            'total_tax_due_usd' => round(max(0, $netVatPayable) + $ptoiPayable + $whtPayable, 2),
            'total_tax_due_khr' => round((max(0, $netVatPayable) + $ptoiPayable + $whtPayable) * $rateKhr, 0),
        ];
    }

    public function gdtTaxReport(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'period' => ['nullable', 'date_format:Y-m'],
        ]);
        $period = (string) (! empty($validated['period']) ? $validated['period'] : now()->format('Y-m'));

        return response()->json(['status' => 'success', 'data' => $this->buildGdtTaxData($tenantId, $period)]);
    }

    public function gdtTaxCsv(Request $request): StreamedResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'period' => ['nullable', 'date_format:Y-m'],
        ]);
        $period = (string) (! empty($validated['period']) ? $validated['period'] : now()->format('Y-m'));

        $d = $this->buildGdtTaxData($tenantId, $period);
        $rows = [
            ['Period', $d['period'], ''],
            ['NBC Exchange Rate (KHR/USD)', (string) $d['exchange_rate_khr'], ''],
            ['Taxable Sales Revenue', number_format($d['taxable_sales_usd'], 2, '.', ''), 'USD'],
            ['Output VAT ('.$d['vat_rate'].'%)', number_format($d['output_vat_usd'], 2, '.', ''), 'USD'],
            ['Input VAT Credit', number_format($d['input_vat_usd'], 2, '.', ''), 'USD'],
            ['Net VAT Payable / (Credit)', number_format($d['net_vat_payable_usd'], 2, '.', ''), 'USD'],
            ['Prepayment of Tax on Income (PToI)', number_format($d['ptoi_payable_usd'], 2, '.', ''), 'USD'],
            ['WHT & Salary Tax Payable', number_format($d['wht_salary_tax_usd'], 2, '.', ''), 'USD'],
            ['Total Tax Due (USD)', number_format($d['total_tax_due_usd'], 2, '.', ''), 'USD'],
            ['Total Tax Due (KHR)', number_format($d['total_tax_due_khr'], 0, '.', ''), 'KHR'],
        ];

        return $this->streamCsv("gdt-monthly-tax-{$period}.csv", ['Line Item', 'Amount', 'Currency'], $rows);
    }

    private function streamCsv(string $filename, array $headers, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            SafeCsv::write($out, $headers);
            foreach ($rows as $r) {
                SafeCsv::write($out, $r);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
