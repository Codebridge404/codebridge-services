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
            'po_qty' => ['required', 'numeric', 'gt:0'],
            'grn_qty' => ['required', 'numeric', 'min:0'],
            'po_amount' => ['required', 'numeric', 'min:0'],
            'invoice_amount' => ['required', 'numeric', 'min:0'],
            'tolerance_pct' => ['sometimes', 'numeric', 'min:0', 'max:25'],
        ]);
        InventorySuiteService::assertOwned('purchase_orders', (int) $v['purchase_order_id'], $tid, 'Purchase order');

        $tol = (float) ($v['tolerance_pct'] ?? 2.0);
        $varAmt = round((float) $v['invoice_amount'] - (float) $v['po_amount'], 2);
        $amtPct = (float) $v['po_amount'] > 0 ? (abs($varAmt) / (float) $v['po_amount']) * 100 : ($varAmt === 0.0 ? 0 : 100);
        $qtyDiff = abs((float) $v['grn_qty'] - (float) $v['po_qty']);
        $status = ($qtyDiff < 0.001 && $amtPct <= $tol) ? 'matched' : 'variance';

        $id = DB::table('inventory_three_way_matches')->insertGetId([
            'tenant_id' => $tid,
            'purchase_order_id' => $v['purchase_order_id'],
            'bill_id' => $v['bill_id'] ?? null,
            'po_qty' => round((float) $v['po_qty'], 4),
            'grn_qty' => round((float) $v['grn_qty'], 4),
            'po_amount' => round((float) $v['po_amount'], 2),
            'invoice_amount' => round((float) $v['invoice_amount'], 2),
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
                ->where('b.outlet_id', $v['outlet_id'])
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
            'counts.*.product_id' => ['required', 'integer'],
            'counts.*.counted_qty' => ['required', 'numeric', 'min:0'],
        ]);

        $actor = $request->user();
        $result = DB::transaction(function () use ($tid, $id, $v, $actor) {
            InventorySuiteService::assertPeriodOpen($tid);
            $s = DB::table('inventory_stocktake_sessions')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($s, 404, 'Stocktake session not found.');
            abort_if($s->status !== 'open', 422, 'Only open stocktake sessions can receive counts.');

            $totalVarValue = 0.0;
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
                $totalVarValue += $varVal;

                DB::table('inventory_stocktake_lines')->where('id', $line->id)->where('tenant_id', $tid)->update([
                    'counted_qty' => $counted,
                    'variance_qty' => $varQty,
                    'variance_value' => $varVal,
                    'updated_at' => now(),
                ]);
            }

            $totalVarValue = round($totalVarValue, 2);
            $needsApproval = abs($totalVarValue) > 0;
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
            $req = DB::table('inventory_discrepancy_approvals')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($req, 404, 'Discrepancy approval not found.');
            abort_if($req->status !== 'pending', 422, 'Discrepancy already reviewed.');
            abort_if((int) $req->requested_by === (int) $actor->id, 403, 'Maker-checker violation: cannot review your own discrepancy.');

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
                $session = DB::table('inventory_stocktake_sessions')->where('id', $req->session_id)->where('tenant_id', $tid)->first();
                $lines = DB::table('inventory_stocktake_lines')->where('session_id', $req->session_id)->where('tenant_id', $tid)->whereNotNull('counted_qty')->get();
                foreach ($lines as $l) {
                    if ((float) $l->variance_qty === 0.0 || ! $session) {
                        continue;
                    }
                    DB::table('inventory_balances')
                        ->where('outlet_id', $session->outlet_id)
                        ->where('product_id', $l->product_id)
                        ->update(['on_hand' => $l->counted_qty, 'available' => $l->counted_qty, 'updated_at' => now()]);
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

        $rows = DB::table('inventory_balances as b')
            ->join('products as p', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('p.tenant_id', $tid))
            ->join('outlets as o', fn ($j) => $j->on('b.outlet_id', '=', 'o.id')->where('o.tenant_id', $tid))
            ->where('b.on_hand', '>', 0)
            ->groupBy('p.id', 'p.sku', 'p.name', 'p.cost_price')
            ->selectRaw('p.id, p.sku, p.name, p.cost_price, SUM(b.on_hand) as total_qty')
            ->orderBy('p.name')
            ->get()
            ->map(function ($r) use ($tid, $method) {
                $qty = round((float) $r->total_qty, 4);
                $unitCost = round((float) $r->cost_price, 4);
                if ($method === 'fifo') {
                    $batchCost = DB::table('inventory_batches')
                        ->where('tenant_id', $tid)
                        ->where('product_id', $r->id)
                        ->where('quantity', '>', 0)
                        ->orderBy('id')
                        ->value('unit_cost');
                    if ($batchCost !== null && (float) $batchCost > 0) {
                        $unitCost = round((float) $batchCost, 4);
                    }
                }
                $r->method = $method;
                $r->total_qty = $qty;
                $r->unit_cost = $unitCost;
                $r->total_value = round($qty * $unitCost, 2);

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
