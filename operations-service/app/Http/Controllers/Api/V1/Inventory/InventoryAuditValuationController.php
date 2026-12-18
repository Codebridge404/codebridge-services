<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phase-2 - 3-Way Match (#15), Blind Stocktake (#17), Discrepancy Approval (#18), Valuation (#24)
 */

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\Inventory\InventorySuiteService;
use App\Support\SafeCsv;
use App\Traits\ResolvesTenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryAuditValuationController extends Controller
{
    use ResolvesTenantContext;

    private function tenantInt(Request $request): int
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for inventory operations.');

        return (int) $tid;
    }

    // #15 Three-Way Invoice Matching (PO vs GRN vs Vendor Bill)
    public function listThreeWayMatches(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_three_way_matches')
            ->where('tenant_id', $tid)
            ->orderByDesc('id')
            ->limit(150)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeThreeWayMatch(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'purchase_order_id' => ['required', 'integer'],
            'bill_id' => ['nullable', 'integer'],
            'goods_receipt_id' => ['nullable', 'integer'],
            'po_qty' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'grn_qty' => ['required_without:goods_receipt_id', 'nullable', 'numeric', 'min:0'],
            'po_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'invoice_amount' => ['required_without:bill_id', 'nullable', 'numeric', 'min:0'],
            'tolerance_pct' => ['sometimes', 'numeric', 'min:0', 'max:25'],
        ]);
        InventorySuiteService::assertOwned('purchase_orders', (int) $v['purchase_order_id'], $tid, 'Purchase order');
        $po = DB::table('purchase_orders')
            ->where('id', (int) $v['purchase_order_id'])
            ->where('tenant_id', $tid)
            ->first();

        $poAmount = round((float) ($po->est_total ?? 0), 2);
        $poQty = isset($v['po_qty']) ? round((float) $v['po_qty'], 4) : 0.0;
        if (Schema::hasTable('purchase_order_lines')) {
            $poLineQuery = DB::table('purchase_order_lines')
                ->where('purchase_order_id', (int) $v['purchase_order_id']);
            if (Schema::hasColumn('purchase_order_lines', 'tenant_id')) {
                $poLineQuery->where('tenant_id', $tid);
            }
            $poLineAgg = $poLineQuery
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(line_total), 0) as total_amt, COALESCE(SUM(quantity), 0) as total_qty')
                ->first();
            if ($poLineAgg && (int) $poLineAgg->cnt > 0) {
                $poAmount = round((float) $poLineAgg->total_amt, 2);
                $poQty = round((float) $poLineAgg->total_qty, 4);
            }
        }
        abort_if($poQty <= 0, 422, 'Purchase order quantity must be greater than zero.');

        $invoiceAmount = isset($v['invoice_amount']) ? round((float) $v['invoice_amount'], 2) : 0.0;
        if (! empty($v['bill_id'])) {
            InventorySuiteService::assertOwned('finance_bills', (int) $v['bill_id'], $tid, 'Vendor bill');
            $bill = DB::table('finance_bills')
                ->where('id', (int) $v['bill_id'])
                ->where('tenant_id', $tid)
                ->first(['grand_total', 'purchase_order_id']);
            abort_if(
                $bill && $bill->purchase_order_id !== null && (int) $bill->purchase_order_id !== (int) $v['purchase_order_id'],
                422,
                'Vendor bill does not belong to the specified purchase order.'
            );
            $invoiceAmount = round((float) ($bill->grand_total ?? 0), 2);
        }

        $grnQty = isset($v['grn_qty']) ? round((float) $v['grn_qty'], 4) : 0.0;
        if (! empty($v['goods_receipt_id']) && Schema::hasTable('goods_receipts') && Schema::hasTable('goods_receipt_lines')) {
            InventorySuiteService::assertOwned('goods_receipts', (int) $v['goods_receipt_id'], $tid, 'Goods receipt');
            $grn = DB::table('goods_receipts')
                ->where('id', (int) $v['goods_receipt_id'])
                ->where('tenant_id', $tid)
                ->first(['purchase_order_id']);
            abort_if(
                ! $grn || (int) ($grn->purchase_order_id ?? 0) !== (int) $v['purchase_order_id'],
                422,
                'Goods receipt does not belong to the specified purchase order.'
            );
            $grnLineQuery = DB::table('goods_receipt_lines')
                ->where('goods_receipt_id', (int) $v['goods_receipt_id']);
            if (Schema::hasColumn('goods_receipt_lines', 'tenant_id')) {
                $grnLineQuery->where('tenant_id', $tid);
            }
            $grnQty = round((float) $grnLineQuery->sum('accepted_quantity'), 4);
        }

        $tol = (float) ($v['tolerance_pct'] ?? 2.0);
        $varAmt = round($invoiceAmount - $poAmount, 2);
        $amtPct = $poAmount > 0 ? (abs($varAmt) / $poAmount) * 100 : ($varAmt === 0.0 ? 0 : 100);
        $qtyDiff = abs($grnQty - $poQty);
        $status = ($qtyDiff < 0.001 && $amtPct <= $tol) ? 'matched' : 'variance';

        $id = DB::table('inventory_three_way_matches')->insertGetId([
            'tenant_id' => $tid,
            'purchase_order_id' => (int) $v['purchase_order_id'],
            'bill_id' => $v['bill_id'] ?? null,
            'po_qty' => $poQty,
            'grn_qty' => $grnQty,
            'po_amount' => $poAmount,
            'invoice_amount' => $invoiceAmount,
            'tolerance_pct' => $tol,
            'variance_amount' => $varAmt,
            'status' => $status,
            'checked_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_three_way_matches')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    // #17 Blind Count & Variance Calculation
    public function listStocktakes(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $sessions = DB::table('inventory_stocktake_sessions')
            ->where('tenant_id', $tid)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $ids = $sessions->pluck('id')->all();
        $lines = empty($ids) ? collect() : DB::table('inventory_stocktake_lines')
            ->where('tenant_id', $tid)
            ->whereIn('session_id', $ids)
            ->get()
            ->groupBy('session_id');

        $data = $sessions->map(function ($s) use ($lines) {
            $sLines = $lines->get($s->id, collect())->map(function ($l) use ($s) {
                if ($s->is_blind && $s->status === 'open') {
                    $l->expected_qty = null;
                    $l->variance_qty = null;
                    $l->variance_value = null;
                }

                return $l;
            })->values();
            $s->lines = $sLines;

            return $s;
        });

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function storeStocktake(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'outlet_id' => ['required', 'integer'],
            'is_blind' => ['sometimes', 'boolean'],
            'product_ids' => ['sometimes', 'array'],
            'product_ids.*' => ['integer'],
        ]);
        InventorySuiteService::assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');

        $session = DB::transaction(function () use ($tid, $v, $request) {
            $ref = 'ST-'.now()->format('Ym').'-'.strtoupper(Str::random(5));
            $now = now();
            $sid = DB::table('inventory_stocktake_sessions')->insertGetId([
                'tenant_id' => $tid,
                'outlet_id' => $v['outlet_id'],
                'reference' => $ref,
                'is_blind' => (bool) ($v['is_blind'] ?? true),
                'status' => 'open',
                'created_by' => $request->user()?->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $balances = DB::table('inventory_balances as b')
                ->join('products as p', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('p.tenant_id', $tid))
                ->where('b.tenant_id', $tid)
                ->where('b.outlet_id', $v['outlet_id'])
                ->whereNull('b.variant_id')
                ->when(! empty($v['product_ids']), fn ($q) => $q->whereIn('b.product_id', $v['product_ids']))
                ->select(['b.product_id', 'b.on_hand', 'p.cost_price'])
                ->limit(500)
                ->get();

            foreach ($balances as $b) {
                DB::table('inventory_stocktake_lines')->insert([
                    'tenant_id' => $tid,
                    'session_id' => $sid,
                    'product_id' => $b->product_id,
                    'expected_qty' => round((float) $b->on_hand, 4),
                    'unit_cost' => round((float) $b->cost_price, 4),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return DB::table('inventory_stocktake_sessions')->where('id', $sid)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $session], 201);
    }

    public function submitStocktakeCount(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'counts' => ['required', 'array', 'min:1'],
            'counts.*.product_id' => ['required', 'integer', 'distinct'],
            'counts.*.counted_qty' => ['required', 'numeric', 'min:0'],
        ]);

        $actor = $request->user();
        $result = DB::transaction(function () use ($tid, $id, $v, $actor) {
            InventorySuiteService::assertPeriodOpen($tid);
            $s = DB::table('inventory_stocktake_sessions')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($s, 404, 'Stocktake session not found.');
            abort_if($s->status !== 'open', 422, 'Only open stocktake sessions can receive counts.');

            foreach ($v['counts'] as $c) {
                $line = DB::table('inventory_stocktake_lines')
                    ->where('tenant_id', $tid)
                    ->where('session_id', $id)
                    ->where('product_id', (int) $c['product_id'])
                    ->first();
                if (! $line) {
                    continue;
                }
                $counted = round((float) $c['counted_qty'], 4);
                $varQty = round($counted - (float) $line->expected_qty, 4);
                $varVal = round($varQty * (float) $line->unit_cost, 2);

                DB::table('inventory_stocktake_lines')->where('id', $line->id)->where('tenant_id', $tid)->update([
                    'counted_qty' => $counted,
                    'variance_qty' => $varQty,
                    'variance_value' => $varVal,
                    'updated_at' => now(),
                ]);
            }

            $totalVarValue = round((float) DB::table('inventory_stocktake_lines')
                ->where('tenant_id', $tid)
                ->where('session_id', $id)
                ->sum('variance_value'), 2);
            $hasQtyVariance = DB::table('inventory_stocktake_lines')
                ->where('tenant_id', $tid)
                ->where('session_id', $id)
                ->whereRaw('ABS(variance_qty) > 0')
                ->exists();
            $needsApproval = $hasQtyVariance || abs($totalVarValue) > 0;
            DB::table('inventory_stocktake_sessions')->where('id', $id)->where('tenant_id', $tid)->update([
                'status' => $needsApproval ? 'pending_approval' : 'completed',
                'submitted_at' => now(),
                'completed_at' => $needsApproval ? null : now(),
                'updated_at' => now(),
            ]);

            if ($needsApproval && $actor?->id) {
                DB::table('inventory_discrepancy_approvals')->insert([
                    'tenant_id' => $tid,
                    'session_id' => $id,
                    'total_variance_value' => $totalVarValue,
                    'status' => 'pending',
                    'requested_by' => $actor->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return DB::table('inventory_stocktake_sessions')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    // #18 Two-Tier Discrepancy Approval Gate (Blocks self-approval)
    public function listDiscrepancies(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_discrepancy_approvals')
            ->where('tenant_id', $tid)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function decideDiscrepancy(Request $request, int $id, string $decision): JsonResponse
    {
        $tid = $this->tenantInt($request);
        abort_unless(in_array($decision, ['approved', 'rejected'], true), 422);
        $v = $request->validate(['notes' => ['nullable', 'string', 'max:400']]);
        $actor = $request->user();
        abort_unless($actor?->id, 401);

        $updated = DB::transaction(function () use ($tid, $id, $decision, $v, $actor, $request) {
            InventorySuiteService::assertPeriodOpen($tid);
            $req = DB::table('inventory_discrepancy_approvals')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($req, 404, 'Discrepancy approval not found.');
            abort_if($req->status !== 'pending', 422, 'Discrepancy already reviewed.');
            abort_if((int) $req->requested_by === (int) $actor->id, 403, 'Maker-checker violation: cannot review your own discrepancy.');

            $session = DB::table('inventory_stocktake_sessions')->where('id', $req->session_id)->where('tenant_id', $tid)->first();
            abort_if(
                $decision === 'approved' && $session && $session->created_by !== null && (int) $session->created_by === (int) $actor->id,
                403,
                'Maker-checker violation: stocktake session creator cannot approve its discrepancy.'
            );

            DB::table('inventory_discrepancy_approvals')->where('id', $id)->where('tenant_id', $tid)->update([
                'status' => $decision,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'notes' => $v['notes'] ?? null,
                'updated_at' => now(),
            ]);

            DB::table('inventory_stocktake_sessions')->where('id', $req->session_id)->where('tenant_id', $tid)->update([
                'status' => $decision === 'approved' ? 'completed' : 'cancelled',
                'completed_at' => $decision === 'approved' ? now() : null,
                'updated_at' => now(),
            ]);

            if ($decision === 'approved') {
                $lines = DB::table('inventory_stocktake_lines')->where('session_id', $req->session_id)->where('tenant_id', $tid)->whereNotNull('counted_qty')->get();
                foreach ($lines as $l) {
                    if ((float) $l->variance_qty === 0.0 || ! $session) {
                        continue;
                    }
                    $bal = DB::table('inventory_balances')
                        ->where('tenant_id', $tid)
                        ->where('outlet_id', $session->outlet_id)
                        ->where('product_id', $l->product_id)
                        ->whereNull('variant_id')
                        ->lockForUpdate()
                        ->first();
                    if ($bal) {
                        $reserved = (float) ($bal->reserved ?? 0);
                        $avail = max(0, round((float) $l->counted_qty - $reserved, 4));
                        DB::table('inventory_balances')
                            ->where('id', $bal->id)
                            ->where('tenant_id', $tid)
                            ->update(['on_hand' => $l->counted_qty, 'available' => $avail, 'updated_at' => now()]);
                        DB::table('inventory_movements')->insert([
                            'tenant_id' => $tid,
                            'outlet_id' => $session->outlet_id,
                            'product_id' => $l->product_id,
                            'quantity_change' => (float) $l->variance_qty,
                            'quantity' => abs((float) $l->variance_qty),
                            'unit_cost' => (float) $l->unit_cost,
                            'movement_type' => 'stocktake_adjustment',
                            'reference_type' => 'inventory_stocktake_sessions',
                            'reference_id' => (string) $req->session_id,
                            'created_by' => $actor->id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
                InventorySuiteService::dispatchWebhookEvent($tid, 'stock.adjusted', ['session_id' => $req->session_id, 'variance_value' => $req->total_variance_value]);
            }

            InventorySuiteService::recordMasterAudit($tid, 'inventory_discrepancy_approvals', (string) $id, "discrepancy.{$decision}", ['session_id' => $req->session_id], $request);

            return DB::table('inventory_discrepancy_approvals')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $updated]);
    }

    public function approveDiscrepancy(Request $request, int $id): JsonResponse
    {
        return $this->decideDiscrepancy($request, $id, 'approved');
    }

    public function rejectDiscrepancy(Request $request, int $id): JsonResponse
    {
        return $this->decideDiscrepancy($request, $id, 'rejected');
    }

    // #24 Financial Inventory Valuation (FIFO & Weighted Average)
    public function valuation(Request $request): JsonResponse|StreamedResponse
    {
        $tid = $this->tenantInt($request);
        $method = $request->query('method', 'avg') === 'fifo' ? 'fifo' : 'avg';

        $batchesByProduct = collect();
        if ($method === 'fifo') {
            $batchQuery = DB::table('inventory_batches')
                ->where('tenant_id', $tid)
                ->where('quantity', '>', 0);
            if (Schema::hasColumn('inventory_batches', 'received_at')) {
                $batchQuery->orderByRaw('CASE WHEN received_at IS NULL THEN 1 ELSE 0 END, received_at ASC');
            }
            $batchesByProduct = $batchQuery
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['product_id', 'quantity', 'unit_cost'])
                ->groupBy('product_id');
        }

        $rows = DB::table('inventory_balances as b')
            ->join('products as p', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('p.tenant_id', $tid))
            ->join('outlets as o', fn ($j) => $j->on('b.outlet_id', '=', 'o.id')->where('o.tenant_id', $tid))
            ->where('b.tenant_id', $tid)
            ->where('b.on_hand', '>', 0)
            ->groupBy('p.id', 'p.sku', 'p.name', 'p.cost_price')
            ->selectRaw('p.id, p.sku, p.name, p.cost_price, SUM(b.on_hand) as total_qty')
            ->orderBy('p.name')
            ->get()
            ->map(function ($r) use ($method, $batchesByProduct) {
                $qty = round((float) $r->total_qty, 4);
                $fallbackCost = round((float) $r->cost_price, 4);
                $unitCost = $fallbackCost;
                $totalValue = round($qty * $unitCost, 2);

                if ($method === 'fifo') {
                    $remaining = $qty;
                    $fifoValue = 0.0;
                    foreach ($batchesByProduct->get($r->id, collect()) as $batch) {
                        if ($remaining <= 0) {
                            break;
                        }
                        $take = min((float) $batch->quantity, $remaining);
                        $layerCost = ((float) $batch->unit_cost > 0) ? (float) $batch->unit_cost : $fallbackCost;
                        $fifoValue += $take * $layerCost;
                        $remaining = round($remaining - $take, 4);
                    }
                    if ($remaining > 0) {
                        $fifoValue += $remaining * $fallbackCost;
                    }
                    $totalValue = round($fifoValue, 2);
                    $unitCost = $qty > 0 ? round($fifoValue / $qty, 4) : $fallbackCost;
                }
                $r->method = $method;
                $r->total_qty = $qty;
                $r->unit_cost = $unitCost;
                $r->total_value = $totalValue;

                return $r;
            });

        $grandTotal = round($rows->sum('total_value'), 2);

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($rows, $grandTotal, $method) {
                $out = fopen('php://output', 'w');
                if (! $out) {
                    return;
                }
                fwrite($out, "\xEF\xBB\xBF");
                SafeCsv::write($out, ['SKU', 'Product', 'Method', 'Qty', 'Unit Cost', 'Total Value']);
                foreach ($rows as $r) {
                    SafeCsv::write($out, [$r->sku, $r->name, strtoupper($method), (string) $r->total_qty, number_format($r->unit_cost, 4, '.', ''), number_format($r->total_value, 2, '.', '')]);
                }
                SafeCsv::write($out, ['', 'TOTAL', strtoupper($method), '', '', number_format($grandTotal, 2, '.', '')]);
                fclose($out);
            }, "inventory-valuation-{$method}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->json(['status' => 'success', 'data' => ['method' => $method, 'rows' => $rows->values(), 'total_value' => $grandTotal]]);
    }
}
