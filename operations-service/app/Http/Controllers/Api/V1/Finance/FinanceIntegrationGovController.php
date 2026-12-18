<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Financial-Phases-4-5, BE-84, BE-86, BE-88, BE-90, BE-91 - Integrations (#13-#18), Budgets (#19), Fixed Assets (#20), Maker-Checker & Audit (#22)
 */

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceLedgerService;
use App\Traits\ResolvesTenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class FinanceIntegrationGovController extends Controller
{
    use ResolvesTenantContext;

    private function requireScopedTenant(Request $request): string
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for accounting operations.');

        return (string) $tid;
    }

    // -------------------------------------------------------------------------
    // #13 POS-to-GL Auto-Poster
    // -------------------------------------------------------------------------

    public function listPosShifts(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        if (! Schema::hasTable('shifts') || ! Schema::hasTable('sales')) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $shifts = DB::table('shifts')
            ->where('tenant_id', (int) $tenantId)
            ->orderByDesc('opened_at')
            ->limit(30)
            ->get();

        $shiftIds = $shifts->pluck('id')->all();
        $salesByShift = empty($shiftIds) ? collect() : DB::table('sales')
            ->where('tenant_id', (int) $tenantId)
            ->whereIn('shift_id', $shiftIds)
            ->where('status', 'completed')
            ->selectRaw('shift_id, COUNT(*) as order_count, SUM(subtotal) as subtotal, SUM(tax_total) as tax_total, SUM(discount_total) as discount_total, SUM(grand_total) as grand_total')
            ->groupBy('shift_id')
            ->get()
            ->keyBy('shift_id');

        $postedKeys = DB::table('finance_journals')
            ->where('tenant_id', (int) $tenantId)
            ->where('source_type', 'pos_shift')
            ->pluck('voucher_number', 'source_id');

        $data = $shifts->map(function ($s) use ($salesByShift, $postedKeys) {
            $agg = $salesByShift->get($s->id);
            $s->order_count = (int) ($agg->order_count ?? 0);
            $s->subtotal = round((float) ($agg->subtotal ?? 0), 2);
            $s->tax_total = round((float) ($agg->tax_total ?? 0), 2);
            $s->discount_total = round((float) ($agg->discount_total ?? 0), 2);
            $s->grand_total = round((float) ($agg->grand_total ?? 0), 2);
            $s->posted_voucher = $postedKeys->get((string) $s->id);

            return $s;
        });

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function posShiftPost(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate(['shift_id' => ['required', 'integer']]);

        abort_unless(Schema::hasTable('shifts') && Schema::hasTable('sales'), 422, 'POS tables not available.');

        $shift = DB::table('shifts')->where('id', $validated['shift_id'])->where('tenant_id', (int) $tenantId)->first();

        abort_unless($shift, 404, 'POS shift not found.');

        $agg = DB::table('sales')
            ->where('tenant_id', (int) $tenantId)
            ->where('shift_id', $shift->id)
            ->where('status', 'completed')
            ->selectRaw('SUM(subtotal) as subtotal, SUM(tax_total) as tax_total, SUM(discount_total) as discount_total, SUM(grand_total) as grand_total')
            ->first();

        $grand = round((float) ($agg->grand_total ?? 0), 2);
        $tax = round((float) ($agg->tax_total ?? 0), 2);
        $netRev = round($grand - $tax, 2);
        abort_if($grand <= 0, 422, 'No completed POS sales found for this shift.');

        $cashAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '1010');
        $lines = [
            ['account_id' => $cashAcc, 'debit' => $grand, 'credit' => 0, 'description' => "POS Shift #{$shift->id} gross receipts"],
        ];
        if ($netRev > 0) {
            $revAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '4000');
            $lines[] = ['account_id' => $revAcc, 'debit' => 0, 'credit' => $netRev, 'description' => "POS Shift #{$shift->id} net sales"];
        }
        if ($tax > 0) {
            $vatAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '2100');
            $lines[] = ['account_id' => $vatAcc, 'debit' => 0, 'credit' => $tax, 'description' => "POS Shift #{$shift->id} Output VAT"];
        }
        abort_if(count($lines) < 2, 422, 'No valid non-zero POS sales revenue or tax amounts found for this shift.');

        $actor = $request->user();
        $journal = FinanceLedgerService::createJournal($tenantId, [
            'entry_date' => Carbon::parse($shift->closed_at ?? $shift->opened_at ?? now())->toDateString(),
            'reference' => "POS-SHIFT-{$shift->id}",
            'description' => "POS Shift #{$shift->id} Auto-Post",
            'outlet_id' => $shift->outlet_id ?? null,
            'source_type' => 'pos_shift',
            'source_id' => (string) $shift->id,
            'idempotency_key' => "t{$tenantId}:pos_shift:{$shift->id}",
        ], $lines, true, $actor?->id, $actor?->name);

        return response()->json(['status' => 'success', 'data' => $journal], 201);
    }

    // -------------------------------------------------------------------------
    // #14 Inventory PO-to-Bill & COGS Sync
    // -------------------------------------------------------------------------

    public function inventorySync(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'purchase_order_id' => ['nullable', 'integer'],
        ]);

        abort_unless(Schema::hasTable('purchase_orders'), 422, 'Purchase orders table not available.');

        $query = DB::table('purchase_orders')
            ->where('tenant_id', (int) $tenantId)
            ->where('status', 'received');
        if (! empty($validated['purchase_order_id'])) {
            $query->where('id', $validated['purchase_order_id']);
        }
        $pos = $query->limit(50)->get();

        $created = [];
        $actor = $request->user();
        DB::transaction(function () use ($tenantId, $pos, &$created, $actor) {
            $now = now();
            foreach ($pos as $po) {
                $exists = DB::table('finance_bills')
                    ->where('tenant_id', (int) $tenantId)
                    ->where('purchase_order_id', $po->id)
                    ->exists();
                if ($exists) {
                    continue;
                }
                $amt = round((float) ($po->est_total ?? 0), 2);
                if ($amt <= 0) {
                    continue;
                }
                $billDate = $po->order_date ? Carbon::parse($po->order_date)->toDateString() : now()->toDateString();
                $billNum = 'PO-BILL-'.$po->id.'-'.strtoupper(Str::random(3));
                $id = DB::table('finance_bills')->insertGetId([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => (int) $tenantId,
                    'bill_number' => $billNum,
                    'supplier_name' => (string) ($po->supplier ?: 'Supplier'),
                    'purchase_order_id' => $po->id,
                    'bill_date' => $billDate,
                    'due_date' => Carbon::parse($billDate)->addDays(30)->toDateString(),
                    'currency' => 'USD',
                    'subtotal' => $amt,
                    'tax_total' => 0,
                    'grand_total' => $amt,
                    'paid_amount' => 0,
                    'status' => 'draft',
                    'notes' => "Synced from PO {$po->po_number}",
                    'created_by' => $actor?->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('finance_bill_lines')->insert([
                    'bill_id' => $id,
                    'description' => "Inventory receipt from PO {$po->po_number}",
                    'quantity' => max(1, (int) ($po->items_count ?? 1)),
                    'unit_price' => round($amt / max(1, (int) ($po->items_count ?? 1)), 2),
                    'line_total' => $amt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $created[] = DB::table('finance_bills')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
            }
        });

        return response()->json(['status' => 'success', 'created_count' => count($created), 'data' => $created], 201);
    }

    // -------------------------------------------------------------------------
    // #15 HRM Payroll Posting
    // -------------------------------------------------------------------------

    public function hrmPayrollPost(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:80'],
            'label' => ['required', 'string', 'max:200'],
            'entry_date' => ['required', 'date'],
            'total_gross' => ['required', 'numeric', 'gt:0'],
            'total_net' => ['required', 'numeric', 'min:0'],
            'total_nssf_employer' => ['sometimes', 'numeric', 'min:0'],
            'total_tax' => ['sometimes', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'in:USD,KHR'],
        ]);

        $gross = round((float) $validated['total_gross'], 2);
        $nssfEmp = round((float) ($validated['total_nssf_employer'] ?? 0), 2);
        $tax = round((float) ($validated['total_tax'] ?? 0), 2);
        $net = round((float) $validated['total_net'], 2);
        $totalDebit = round($gross + $nssfEmp, 2);
        $otherWithholding = round($totalDebit - $net - $tax - $nssfEmp, 2);
        abort_if($otherWithholding < -0.01, 422, 'Net pay + tax exceeds gross payroll.');

        $salExp = FinanceLedgerService::getAccountIdByCode($tenantId, '6010');
        $nssfExp = FinanceLedgerService::getAccountIdByCode($tenantId, '6020');
        $salPay = FinanceLedgerService::getAccountIdByCode($tenantId, '2200');
        $taxPay = FinanceLedgerService::getAccountIdByCode($tenantId, '2110');
        $nssfPay = FinanceLedgerService::getAccountIdByCode($tenantId, '2120');

        $lines = [];
        if ($gross > 0) {
            $lines[] = ['account_id' => $salExp, 'debit' => $gross, 'credit' => 0, 'description' => "Gross Payroll: {$validated['label']}"];
        }
        if ($nssfEmp > 0) {
            $lines[] = ['account_id' => $nssfExp, 'debit' => $nssfEmp, 'credit' => 0, 'description' => 'NSSF Employer Contribution'];
        }
        if ($net > 0) {
            $lines[] = ['account_id' => $salPay, 'debit' => 0, 'credit' => $net, 'description' => 'Net Salaries Payable'];
        }
        $taxCredit = round($tax + max(0, $otherWithholding), 2);
        if ($taxCredit > 0) {
            $lines[] = ['account_id' => $taxPay, 'debit' => 0, 'credit' => $taxCredit, 'description' => 'Salary Tax & Deductions Payable'];
        }
        if ($nssfEmp > 0) {
            $lines[] = ['account_id' => $nssfPay, 'debit' => 0, 'credit' => $nssfEmp, 'description' => 'NSSF Payable'];
        }
        abort_if(count($lines) < 2, 422, 'Payroll posting requires at least 2 non-zero journal lines.');

        $actor = $request->user();
        $journal = FinanceLedgerService::createJournal($tenantId, [
            'entry_date' => Carbon::parse($validated['entry_date'])->toDateString(),
            'reference' => $validated['reference'],
            'description' => "HRM Payroll: {$validated['label']}",
            'currency' => $validated['currency'] ?? 'USD',
            'source_type' => 'hrm_payroll',
            'source_id' => $validated['reference'],
            'idempotency_key' => "t{$tenantId}:payroll:{$validated['reference']}",
        ], $lines, true, $actor?->id, $actor?->name);

        return response()->json(['status' => 'success', 'data' => $journal], 201);
    }

    // -------------------------------------------------------------------------
    // #16 & #17 SaaS Subscriptions & Meeting Facility Cost Allocations
    // -------------------------------------------------------------------------

    public function listCostAllocations(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $module = $request->query('source_module');
        $rows = DB::table('finance_cost_allocations')
            ->where('tenant_id', (int) $tenantId)
            ->when($module, fn ($q) => $q->where('source_module', $module))
            ->orderByDesc('incurred_date')
            ->orderByDesc('id')
            ->limit(150)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeCostAllocation(Request $request, ?string $forcedModule = null): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'source_module' => [$forcedModule ? 'sometimes' : 'required', 'in:subscription,meetings,other'],
            'reference' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:300'],
            'department_name' => ['required', 'string', 'max:120'],
            'outlet_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['sometimes', 'in:USD,KHR'],
            'incurred_date' => ['required', 'date'],
        ]);

        FinanceLedgerService::assertOwned('outlets', isset($validated['outlet_id']) ? (int) $validated['outlet_id'] : null, $tenantId, 'Outlet');

        $module = $forcedModule ?? $validated['source_module'];
        $actor = $request->user();
        $row = DB::transaction(function () use ($tenantId, $validated, $module, $actor) {
            $expCode = $module === 'subscription' ? '6100' : ($module === 'meetings' ? '6200' : '6300');
            $expAcc = FinanceLedgerService::getAccountIdByCode($tenantId, $expCode);
            $apAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '2010');

            $amt = round((float) $validated['amount'], 2);
            $date = Carbon::parse($validated['incurred_date'])->toDateString();

            $journal = FinanceLedgerService::createJournal($tenantId, [
                'entry_date' => $date,
                'reference' => $validated['reference'] ?? strtoupper($module),
                'description' => "[{$validated['department_name']}] {$validated['description']}",
                'currency' => $validated['currency'] ?? 'USD',
                'outlet_id' => $validated['outlet_id'] ?? null,
                'source_type' => "cost_{$module}",
            ], [
                ['account_id' => $expAcc, 'debit' => $amt, 'credit' => 0, 'description' => $validated['description']],
                ['account_id' => $apAcc, 'debit' => 0, 'credit' => $amt, 'description' => "Allocation: {$validated['department_name']}"],
            ], true, $actor?->id, $actor?->name);

            $id = DB::table('finance_cost_allocations')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => (int) $tenantId,
                'source_module' => $module,
                'reference' => $validated['reference'] ?? null,
                'description' => $validated['description'],
                'department_name' => $validated['department_name'],
                'outlet_id' => $validated['outlet_id'] ?? null,
                'amount' => $amt,
                'currency' => $validated['currency'] ?? 'USD',
                'incurred_date' => $date,
                'journal_id' => $journal->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('finance_cost_allocations')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        });

        return response()->json(['status' => 'success', 'data' => $row], 201);
    }

    public function subscriptionPost(Request $request): JsonResponse
    {
        return $this->storeCostAllocation($request, 'subscription');
    }

    // -------------------------------------------------------------------------
    // #18 Inter-Branch Transfer
    // -------------------------------------------------------------------------

    public function interbranchTransfer(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'from_account_id' => ['required', 'integer'],
            'to_account_id' => ['required', 'integer', 'different:from_account_id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'entry_date' => ['required', 'date'],
            'from_outlet_id' => ['nullable', 'integer'],
            'to_outlet_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:300'],
        ]);

        FinanceLedgerService::assertOwned('outlets', isset($validated['from_outlet_id']) ? (int) $validated['from_outlet_id'] : null, $tenantId, 'Source outlet');
        FinanceLedgerService::assertOwned('outlets', isset($validated['to_outlet_id']) ? (int) $validated['to_outlet_id'] : null, $tenantId, 'Destination outlet');

        $amt = round((float) $validated['amount'], 2);
        $actor = $request->user();
        $journal = FinanceLedgerService::createJournal($tenantId, [
            'entry_date' => Carbon::parse($validated['entry_date'])->toDateString(),
            'reference' => $validated['reference'] ?? 'XFER',
            'description' => "Inter-Branch Transfer: {$validated['description']}",
            'source_type' => 'interbranch_transfer',
        ], [
            ['account_id' => (int) $validated['to_account_id'], 'debit' => $amt, 'credit' => 0, 'description' => 'Transfer In', 'outlet_id' => $validated['to_outlet_id'] ?? null],
            ['account_id' => (int) $validated['from_account_id'], 'debit' => 0, 'credit' => $amt, 'description' => 'Transfer Out', 'outlet_id' => $validated['from_outlet_id'] ?? null],
        ], true, $actor?->id, $actor?->name);

        return response()->json(['status' => 'success', 'data' => $journal], 201);
    }

    // -------------------------------------------------------------------------
    // #19 Budgets & Variance
    // -------------------------------------------------------------------------

    public function listBudgets(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
        ]);
        $year = (int) (! empty($validated['year']) ? $validated['year'] : now()->year);

        $budgets = DB::table('finance_budgets as b')
            ->join('finance_accounts as a', 'b.account_id', '=', 'a.id')
            ->where('b.tenant_id', (int) $tenantId)
            ->where('b.year', $year)
            ->select(['b.*', 'a.code as account_code', 'a.name as account_name', 'a.name_km as account_name_km', 'a.type as account_type'])
            ->orderBy('a.code')
            ->get();

        $accountIds = $budgets->pluck('account_id')->unique()->values()->all();
        $monthExpr = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%m', j.entry_date) AS INTEGER)"
            : 'EXTRACT(MONTH FROM j.entry_date)';

        $actualRows = empty($accountIds) ? collect() : DB::table('finance_journal_lines as l')
            ->join('finance_journals as j', 'l.journal_id', '=', 'j.id')
            ->where('l.tenant_id', (int) $tenantId)
            ->where('j.tenant_id', (int) $tenantId)
            ->whereIn('j.status', ['posted', 'reversed'])
            ->whereIn('l.account_id', $accountIds)
            ->whereBetween('j.entry_date', ["{$year}-01-01", "{$year}-12-31"])
            ->selectRaw("l.account_id, l.outlet_id, {$monthExpr} as entry_month, SUM(l.debit - l.credit) as net_debit")
            ->groupByRaw("l.account_id, l.outlet_id, {$monthExpr}")
            ->get();

        $data = $budgets->map(function ($b) use ($actualRows) {
            $netDebit = (float) $actualRows
                ->filter(function ($r) use ($b) {
                    if ((int) $r->account_id !== (int) $b->account_id) {
                        return false;
                    }
                    if ($b->month !== null && (int) $r->entry_month !== (int) $b->month) {
                        return false;
                    }
                    if ($b->outlet_id !== null && ($r->outlet_id === null || (int) $r->outlet_id !== (int) $b->outlet_id)) {
                        return false;
                    }

                    return true;
                })
                ->sum('net_debit');

            $isCreditNormal = in_array($b->account_type, ['revenue', 'liability', 'equity'], true);
            $actual = round($isCreditNormal ? -$netDebit : $netDebit, 2);
            if ($actual == 0.0) {
                $actual = 0.0;
            }
            $budget = round((float) $b->budget_amount, 2);
            $b->actual_amount = $actual;
            $b->variance = round($budget - $actual, 2);
            $b->utilization_pct = $budget > 0 ? round(($actual / $budget) * 100, 1) : 0;

            return $b;
        });

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function storeBudget(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'account_id' => ['required', 'integer'],
            'outlet_id' => ['nullable', 'integer'],
            'year' => ['required', 'integer', 'min:2020', 'max:2040'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'budget_amount' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        FinanceLedgerService::assertOwned('outlets', isset($validated['outlet_id']) ? (int) $validated['outlet_id'] : null, $tenantId, 'Outlet');

        abort_unless(
            DB::table('finance_accounts')->where('id', $validated['account_id'])->where('tenant_id', (int) $tenantId)->exists(),
            422,
            'Account does not belong to this organization.'
        );

        $id = DB::table('finance_budgets')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => (int) $tenantId,
            'account_id' => $validated['account_id'],
            'outlet_id' => $validated['outlet_id'] ?? null,
            'year' => $validated['year'],
            'month' => $validated['month'] ?? null,
            'budget_amount' => round((float) $validated['budget_amount'], 2),
            'notes' => $validated['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('finance_budgets')->where('id', $id)->where('tenant_id', (int) $tenantId)->first()], 201);
    }

    public function destroyBudget(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $deleted = DB::table('finance_budgets')->where('id', $id)->where('tenant_id', (int) $tenantId)->delete();

        abort_unless($deleted > 0, 404, 'Budget not found.');

        return response()->json(['status' => 'success', 'message' => 'Budget deleted.']);
    }

    // -------------------------------------------------------------------------
    // #20 Fixed Assets & Monthly Depreciation
    // -------------------------------------------------------------------------

    public function listFixedAssets(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $rows = DB::table('finance_fixed_assets')
            ->where('tenant_id', (int) $tenantId)
            ->orderByDesc('acquisition_date')
            ->get()
            ->map(function ($a) {
                $a->net_book_value = round(max((float) $a->salvage_value, (float) $a->purchase_cost - (float) $a->accumulated_depreciation), 2);
                $depreciable = max(0, (float) $a->purchase_cost - (float) $a->salvage_value);
                $a->monthly_depreciation = $a->useful_life_months > 0 ? round($depreciable / $a->useful_life_months, 2) : 0;

                return $a;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeFixedAsset(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'asset_code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:180'],
            'category' => ['sometimes', 'string', 'max:80'],
            'acquisition_date' => ['required', 'date'],
            'purchase_cost' => ['required', 'numeric', 'gt:0'],
            'salvage_value' => ['sometimes', 'numeric', 'min:0'],
            'useful_life_months' => ['required', 'integer', 'min:1', 'max:600'],
        ]);

        $salvage = round((float) ($validated['salvage_value'] ?? 0), 2);
        abort_if($salvage > (float) $validated['purchase_cost'], 422, 'Salvage value cannot exceed purchase cost.');

        $exists = DB::table('finance_fixed_assets')->where('tenant_id', (int) $tenantId)->where('asset_code', trim($validated['asset_code']))->exists();
        abort_if($exists, 422, 'Asset code already exists.');

        $id = DB::table('finance_fixed_assets')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => (int) $tenantId,
            'asset_code' => trim($validated['asset_code']),
            'name' => trim($validated['name']),
            'category' => $validated['category'] ?? 'equipment',
            'acquisition_date' => Carbon::parse($validated['acquisition_date'])->toDateString(),
            'purchase_cost' => round((float) $validated['purchase_cost'], 2),
            'salvage_value' => $salvage,
            'useful_life_months' => (int) $validated['useful_life_months'],
            'accumulated_depreciation' => 0,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('finance_fixed_assets')->where('id', $id)->where('tenant_id', (int) $tenantId)->first()], 201);
    }

    public function runDepreciation(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
        ]);

        $period = $validated['period'];
        $entryDate = Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->toDateString();
        $actor = $request->user();

        $result = DB::transaction(function () use ($tenantId, $period, $entryDate, $actor) {
            $assets = DB::table('finance_fixed_assets')
                ->where('tenant_id', (int) $tenantId)
                ->where('status', 'active')
                ->where('acquisition_date', '<=', $entryDate)
                ->where(fn ($q) => $q->whereNull('last_depreciated_period')->orWhere('last_depreciated_period', '<', $period))
                ->lockForUpdate()
                ->get();

            $totalDep = 0.0;
            $processed = 0;
            foreach ($assets as $a) {
                $maxDep = round(max(0, (float) $a->purchase_cost - (float) $a->salvage_value - (float) $a->accumulated_depreciation), 2);
                if ($maxDep <= 0) {
                    continue;
                }
                $monthly = round(((float) $a->purchase_cost - (float) $a->salvage_value) / max(1, (int) $a->useful_life_months), 2);
                $charge = min($monthly, $maxDep);
                $newAccum = round((float) $a->accumulated_depreciation + $charge, 2);
                $fully = $newAccum >= round((float) $a->purchase_cost - (float) $a->salvage_value, 2);

                DB::table('finance_fixed_assets')->where('id', $a->id)->where('tenant_id', (int) $tenantId)->update([
                    'accumulated_depreciation' => $newAccum,
                    'last_depreciated_period' => $period,
                    'status' => $fully ? 'fully_depreciated' : 'active',
                    'updated_at' => now(),
                ]);
                $totalDep += $charge;
                $processed++;
            }

            $totalDep = round($totalDep, 2);
            if ($totalDep <= 0) {
                return ['processed' => 0, 'total_depreciation' => 0, 'journal' => null];
            }

            $depExp = FinanceLedgerService::getAccountIdByCode($tenantId, '6400');
            $accumAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '1590');
            $journal = FinanceLedgerService::createJournal($tenantId, [
                'entry_date' => $entryDate,
                'reference' => "DEP-{$period}",
                'description' => "Monthly Straight-Line Depreciation ({$period})",
                'source_type' => 'depreciation',
                'source_id' => $period,
                'idempotency_key' => "t{$tenantId}:dep:{$period}",
            ], [
                ['account_id' => $depExp, 'debit' => $totalDep, 'credit' => 0, 'description' => "Depreciation Expense {$period}"],
                ['account_id' => $accumAcc, 'debit' => 0, 'credit' => $totalDep, 'description' => "Accumulated Depreciation {$period}"],
            ], true, $actor?->id, $actor?->name);

            return ['processed' => $processed, 'total_depreciation' => $totalDep, 'journal' => $journal];
        });

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    // -------------------------------------------------------------------------
    // #22 Maker-Checker Approvals & Audit Logs
    // -------------------------------------------------------------------------

    public function listApprovals(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $status = $request->query('status');
        $rows = DB::table('finance_approvals')
            ->where('tenant_id', (int) $tenantId)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeApproval(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'entity_type' => ['required', 'in:journal,bill,period_unlock'],
            'entity_id' => ['required', 'integer'],
            'amount' => ['sometimes', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:400'],
        ]);

        $actor = $request->user();

        abort_unless($actor?->id, 401);

        $entityTable = match ($validated['entity_type']) {
            'journal' => 'finance_journals',
            'bill' => 'finance_bills',
            'period_unlock' => 'finance_periods',
        };

        abort_unless(
            DB::table($entityTable)->where('id', $validated['entity_id'])->where('tenant_id', (int) $tenantId)->exists(),
            404,
            'Target entity not found in this organization.'
        );

        $id = DB::table('finance_approvals')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => (int) $tenantId,
            'entity_type' => $validated['entity_type'],
            'entity_id' => $validated['entity_id'],
            'amount' => round((float) ($validated['amount'] ?? 0), 2),
            'reason' => $validated['reason'],
            'status' => 'pending',
            'requested_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        FinanceLedgerService::recordAudit($tenantId, 'finance.approval.requested', 'finance_approvals', (string) $id, $validated, $actor->id, $actor->name);

        return response()->json(['status' => 'success', 'data' => DB::table('finance_approvals')->where('id', $id)->where('tenant_id', (int) $tenantId)->first()], 201);
    }

    public function approveRequest(Request $request, int $id): JsonResponse
    {
        return $this->reviewApproval($request, $id, 'approved');
    }

    public function rejectRequest(Request $request, int $id): JsonResponse
    {
        return $this->reviewApproval($request, $id, 'rejected');
    }

    private function reviewApproval(Request $request, int $id, string $decision): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate(['review_notes' => ['nullable', 'string', 'max:400']]);
        $actor = $request->user();

        abort_unless($actor?->id, 401);

        $updated = DB::transaction(function () use ($tenantId, $id, $decision, $validated, $actor) {
            $req = DB::table('finance_approvals')->where('id', $id)->where('tenant_id', (int) $tenantId)->lockForUpdate()->first();

            abort_unless($req, 404, 'Approval request not found.');
            abort_if($req->status !== 'pending', 422, 'Approval request has already been reviewed.');
            abort_if((int) $req->requested_by === (int) $actor->id, 403, 'Maker-checker violation: you cannot approve or reject your own request.');

            DB::table('finance_approvals')->where('id', $id)->where('tenant_id', (int) $tenantId)->update([
                'status' => $decision,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'review_notes' => $validated['review_notes'] ?? null,
                'updated_at' => now(),
            ]);

            if ($decision === 'approved' && $req->entity_type === 'period_unlock') {
                DB::table('finance_periods')
                    ->where('id', $req->entity_id)
                    ->where('tenant_id', (int) $tenantId)
                    ->update(['status' => 'open', 'closed_by' => null, 'closed_at' => null, 'updated_at' => now()]);
            }

            FinanceLedgerService::recordAudit($tenantId, "finance.approval.{$decision}", 'finance_approvals', (string) $id, ['entity_type' => $req->entity_type, 'entity_id' => $req->entity_id], $actor->id, $actor->name);

            return DB::table('finance_approvals')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        });

        return response()->json(['status' => 'success', 'data' => $updated]);
    }

    public function listAuditLogs(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $rows = DB::table('finance_audit_logs')
            ->where('tenant_id', (int) $tenantId)
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }
}
