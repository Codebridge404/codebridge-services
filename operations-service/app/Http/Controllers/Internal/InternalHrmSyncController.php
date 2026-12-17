<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-4 - Internal Operations Sync for POS Commissions (#12), Payroll Ledger (#13), Inventory Custody (#15)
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

        $tenantId = (string) $validated['tenant_id'];
        if (! Schema::hasTable('shifts')) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $shifts = DB::table('shifts')
            ->where('tenant_id', $tenantId)
            ->whereBetween('opened_at', [$validated['from'].' 00:00:00', $validated['to'].' 23:59:59'])
            ->selectRaw('user_id, COUNT(*) as shift_count, SUM(COALESCE(net_sales, total_sales, 0)) as total_sales')
            ->groupBy('user_id')
            ->get();

        return response()->json(['status' => 'success', 'data' => $shifts]);
    }

    public function recordPayrollExpense(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'integer'],
            'payroll_run_uuid' => ['required', 'string', 'max:64'],
            'label' => ['required', 'string', 'max:150'],
            'total_net' => ['required', 'numeric', 'min:0'],
            'total_gross' => ['required', 'numeric', 'min:0'],
            'total_nssf_employer' => ['sometimes', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'max:10'],
            'pay_date' => ['nullable', 'date'],
        ]);

        $voucherRef = 'PAY-'.strtoupper(substr(str_replace('-', '', $validated['payroll_run_uuid']), 0, 10));
        $tenantId = (string) $validated['tenant_id'];
        $payDate = $validated['pay_date'] ?: now()->toDateString();
        $gross = round((float) $validated['total_gross'], 2);
        $net = round((float) $validated['total_net'], 2);
        $nssfEmp = round((float) ($validated['total_nssf_employer'] ?? 0), 2);
        $totalEmployerCost = round($gross + $nssfEmp, 2);

        if (Schema::hasTable('expenses')) {
            $exists = DB::table('expenses')
                ->where('tenant_id', $tenantId)
                ->where('expense_ref', $voucherRef)
                ->exists();
            if (! $exists) {
                DB::table('expenses')->insert([
                    'tenant_id' => $tenantId,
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

        $journalId = null;
        if (Schema::hasTable('finance_journals') && Schema::hasTable('finance_accounts') && $totalEmployerCost > 0) {
            try {
                $salExp = FinanceLedgerService::getAccountIdByCode($tenantId, '6010');
                $nssfExp = FinanceLedgerService::getAccountIdByCode($tenantId, '6020');
                $salPay = FinanceLedgerService::getAccountIdByCode($tenantId, '2200');
                $taxPay = FinanceLedgerService::getAccountIdByCode($tenantId, '2110');
                $nssfPay = FinanceLedgerService::getAccountIdByCode($tenantId, '2120');

                $lines = [['account_id' => $salExp, 'debit' => $gross, 'credit' => 0, 'description' => "Gross Payroll: {$validated['label']}"]];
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

                $journal = FinanceLedgerService::createJournal($tenantId, [
                    'entry_date' => $payDate,
                    'reference' => $voucherRef,
                    'description' => "HRM Payroll Sync: {$validated['label']}",
                    'currency' => $validated['currency'] ?: 'USD',
                    'source_type' => 'hrm_payroll',
                    'source_id' => $validated['payroll_run_uuid'],
                    'idempotency_key' => "t{$tenantId}:payroll:{$voucherRef}",
                ], $lines, true);
                $journalId = $journal->id;
            } catch (\Throwable) {
                // Keep expense sync resilient if period is locked
            }
        }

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
            ->where('tenant_id', (string) $validated['tenant_id'])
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
