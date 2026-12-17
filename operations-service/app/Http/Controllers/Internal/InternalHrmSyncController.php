<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-4 - Internal Operations Sync for POS Commissions (#12), Payroll Ledger (#13), Inventory Custody (#15)
 */

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

        if (Schema::hasTable('expenses')) {
            $totalEmployerCost = round((float) $validated['total_gross'] + (float) ($validated['total_nssf_employer'] ?? 0), 2);
            $payload = [
                'tenant_id' => (string) $validated['tenant_id'],
                'title' => 'Payroll: '.$validated['label'],
                'category' => 'payroll',
                'amount' => $totalEmployerCost,
                'currency' => $validated['currency'],
                'expense_date' => $validated['pay_date'] ?: now()->toDateString(),
                'notes' => "Voucher {$voucherRef} | Net: {$validated['total_net']} | Gross: {$validated['total_gross']}",
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('expenses', 'uuid')) {
                $payload['uuid'] = (string) Str::uuid();
            }
            if (Schema::hasColumn('expenses', 'reference_number')) {
                $payload['reference_number'] = $voucherRef;
            }
            // Filter strictly to existing columns for schema safety
            $columns = array_flip(Schema::getColumnListing('expenses'));
            $filtered = array_intersect_key($payload, $columns);
            DB::table('expenses')->insert($filtered);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'voucher_ref' => $voucherRef,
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
