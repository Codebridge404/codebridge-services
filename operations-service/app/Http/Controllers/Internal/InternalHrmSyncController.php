<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: HRM-Phase-4, BE-87, BE-91 - Internal Operations Sync for POS Commissions (#12), Payroll Ledger (#13), Inventory Custody (#15)
 */

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InternalHrmSyncController extends Controller
{
    public function posCommissions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'integer'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date'],
        ]);

        $tenantId = (int) $validated['tenant_id'];
        if (! Schema::hasTable('shifts') || ! Schema::hasTable('sales')) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $shifts = DB::table('shifts as sh')
            ->leftJoin('sales as s', function ($join) use ($tenantId) {
                $join->on('s.shift_id', '=', 'sh.id')
                    ->where('s.tenant_id', $tenantId)
                    ->where('s.status', 'completed');
            })
            ->where('sh.tenant_id', $tenantId)
            ->whereBetween('sh.opened_at', [$validated['from'].' 00:00:00', $validated['to'].' 23:59:59'])
            ->selectRaw('sh.user_id, COUNT(DISTINCT sh.id) as shift_count, SUM(COALESCE(s.grand_total, 0)) as total_sales')
            ->groupBy('sh.user_id')
            ->get();

        return response()->json(['status' => 'success', 'data' => $shifts]);
    }

    public function recordPayrollExpense(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'integer'],
            'payroll_run_uuid' => ['required', 'string', 'max:64'],
            'label' => ['required', 'string', 'max:150'],
            'total_net' => ['required', 'numeric', 'min:0', 'lte:total_gross'],
            'total_gross' => ['required', 'numeric', 'min:0'],
            'total_nssf_employer' => ['sometimes', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'max:10'],
            'pay_date' => ['nullable', 'date'],
        ]);

        $voucherRef = 'PAY-'.strtoupper(substr(str_replace('-', '', $validated['payroll_run_uuid']), 0, 10));
        $tenantIdInt = (int) $validated['tenant_id'];
        $tenantId = (string) $tenantIdInt;
        $payDate = $validated['pay_date'] ?: now()->toDateString();
        $gross = round((float) $validated['total_gross'], 2);
        $net = round((float) $validated['total_net'], 2);
        $nssfEmp = round((float) ($validated['total_nssf_employer'] ?? 0), 2);
        $totalEmployerCost = round($gross + $nssfEmp, 2);

        $hasExpenses = Schema::hasTable('expenses');
        $hasFinance = Schema::hasTable('finance_journals') && Schema::hasTable('finance_accounts');

        $journalId = DB::transaction(function () use ($hasExpenses, $hasFinance, $tenantIdInt, $tenantId, $voucherRef, $validated, $net, $gross, $nssfEmp, $totalEmployerCost, $payDate) {
            if ($hasExpenses) {
                $exists = DB::table('expenses')
                    ->where('tenant_id', $tenantIdInt)
                    ->where('expense_ref', $voucherRef)
                    ->exists();
                if (! $exists) {
                    DB::table('expenses')->insert([
                        'tenant_id' => $tenantIdInt,
                        'expense_ref' => $voucherRef,
                        'category' => 'payroll',
                        'description' => "Payroll: {$validated['label']} | Net: {$net} | Gross: {$gross}",
                        'amount' => $totalEmployerCost,
                        'date_paid' => $payDate,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            if (! $hasFinance || $totalEmployerCost <= 0) {
                return null;
            }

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
                $lines[] = ['account_id' => $nssfExp, 'debit' => $nssfEmp, 'credit' => 0, 'description' => 'NSSF Employer'];
            }
            if ($net > 0) {
                $lines[] = ['account_id' => $salPay, 'debit' => 0, 'credit' => $net, 'description' => 'Net Salaries Payable'];
            }
            $withheld = round($gross - $net, 2);
            if ($withheld > 0) {
                $lines[] = ['account_id' => $taxPay, 'debit' => 0, 'credit' => $withheld, 'description' => 'Tax & Deductions Payable'];
            }
            if ($nssfEmp > 0) {
                $lines[] = ['account_id' => $nssfPay, 'debit' => 0, 'credit' => $nssfEmp, 'description' => 'NSSF Payable'];
            }

            if (count($lines) < 2) {
                return null;
            }

            $journal = FinanceLedgerService::createJournal($tenantId, [
                'entry_date' => $payDate,
                'reference' => $voucherRef,
                'description' => "HRM Payroll Sync: {$validated['label']}",
                'currency' => $validated['currency'] ?: 'USD',
                'source_type' => 'hrm_payroll',
                'source_id' => $validated['payroll_run_uuid'],
                'idempotency_key' => "t{$tenantIdInt}:payroll:{$voucherRef}",
            ], $lines, true);

            return $journal->id;
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'voucher_ref' => $voucherRef,
                'journal_id' => $journalId,
                'recorded_at' => now()->toIso8601String(),
            ],
        ], 201);
    }

    public function inventoryActions(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'integer'],
        ]);

        if (! Schema::hasTable('inventory_movements')) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $hasCreatedBy = Schema::hasColumn('inventory_movements', 'created_by');
        $hasUserId = Schema::hasColumn('inventory_movements', 'user_id');

        $query = DB::table('inventory_movements')
            ->where('tenant_id', (int) $validated['tenant_id'])
            ->where(function ($q) use ($userId, $hasCreatedBy, $hasUserId) {
                if ($hasUserId) {
                    $q->where('user_id', $userId);
                }
                if ($hasCreatedBy) {
                    $q->orWhere('created_by', $userId);
                }
            })
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return response()->json(['status' => 'success', 'data' => $query]);
    }
}
