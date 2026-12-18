<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phase-3 - ABC (#25), BOM (#26), Landed Cost (#27), Multi-Currency PO (#30), Forecast (#35), Shrinkage (#40)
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
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryAnalyticsCostingController extends Controller
{
    use ResolvesTenantContext;

    private function tenantInt(Request $request): int
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for inventory operations.');

        return (int) $tid;
    }

    // #25 ABC Pareto & Dead Stock
    public function abcAnalytics(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $since = now()->subDays(90)->toDateTimeString();

        $sales = Schema::hasTable('sale_lines') && Schema::hasTable('sales')
            ? DB::table('sale_lines as sl')
                ->join('sales as s', fn ($j) => $j->on('sl.sale_id', '=', 's.id')->where('s.tenant_id', $tid)->where('s.status', 'completed'))
                ->where('sl.tenant_id', $tid)
                ->where('s.created_at', '>=', $since)
                ->groupBy('sl.product_id')
                ->selectRaw('sl.product_id, SUM(sl.quantity) as units_sold, SUM(sl.subtotal) as revenue, MAX(s.created_at) as last_sold_at')
                ->get()
                ->keyBy('product_id')
            : collect();

        $products = DB::table('products')
            ->where('tenant_id', $tid)
            ->select(['id', 'sku', 'name', 'cost_price', 'selling_price'])
            ->get()
            ->map(function ($p) use ($sales) {
                $s = $sales->get($p->id);
                $p->units_sold_90d = round((float) ($s->units_sold ?? 0), 2);
                $p->revenue_90d = round((float) ($s->revenue ?? 0), 2);
                $p->last_sold_at = $s->last_sold_at ?? null;
                $p->is_dead_stock = $p->units_sold_90d <= 0;

                return $p;
            })
            ->sortByDesc('revenue_90d')
            ->values();

        $totalRev = (float) $products->sum('revenue_90d');
        $cum = 0.0;
        $classified = $products->map(function ($p) use ($totalRev, &$cum) {
            $cum += $p->revenue_90d;
            $share = $totalRev > 0 ? ($cum / $totalRev) * 100 : 100;
            $p->abc_class = $p->revenue_90d <= 0 ? 'C' : ($share <= 80 ? 'A' : ($share <= 95 ? 'B' : 'C'));
            $p->cumulative_pct = round($share, 1);

            return $p;
        });

        return response()->json(['status' => 'success', 'data' => ['total_revenue_90d' => round($totalRev, 2), 'items' => $classified]]);
    }

    // #26 BOM & Kitting
    public function listBoms(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $boms = DB::table('inventory_boms')->where('tenant_id', $tid)->orderBy('name')->get();
        $ids = $boms->pluck('id')->all();
        $items = empty($ids) ? collect() : DB::table('inventory_bom_items')->where('tenant_id', $tid)->whereIn('bom_id', $ids)->get()->groupBy('bom_id');

        return response()->json([
            'status' => 'success',
            'data' => $boms->map(function ($b) use ($items) {
                $b->items = $items->get($b->id, collect())->values();

                return $b;
            }),
        ]);
    }

    public function storeBom(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:160'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.component_product_id' => ['required', 'integer'],
            'items.*.quantity_required' => ['required', 'numeric', 'gt:0'],
        ]);
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Kit product');
        foreach ($v['items'] as $it) {
            InventorySuiteService::assertOwned('products', (int) $it['component_product_id'], $tid, 'Component product');
        }

        $bom = DB::transaction(function () use ($tid, $v) {
            abort_if(
                DB::table('inventory_boms')
                    ->where('tenant_id', $tid)
                    ->where('product_id', (int) $v['product_id'])
                    ->exists(),
                422,
                'A BOM already exists for this product.'
            );
            $now = now();
            $id = DB::table('inventory_boms')->insertGetId([
                'tenant_id' => $tid,
                'product_id' => $v['product_id'],
                'name' => trim($v['name']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ($v['items'] as $it) {
                DB::table('inventory_bom_items')->insert([
                    'tenant_id' => $tid,
                    'bom_id' => $id,
                    'component_product_id' => $it['component_product_id'],
                    'quantity_required' => round((float) $it['quantity_required'], 4),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return DB::table('inventory_boms')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $bom], 201);
    }

    public function deleteBom(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $deleted = DB::table('inventory_boms')->where('id', $id)->where('tenant_id', $tid)->delete();
        abort_unless($deleted > 0, 404, 'BOM not found.');

        return response()->json(['status' => 'success', 'message' => 'BOM deleted.']);
    }

    public function assembleBom(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'outlet_id' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        InventorySuiteService::assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');

        $qty = round((float) $v['quantity'], 4);
        $actorId = $request->user()?->id ?? 0;

        DB::transaction(function () use ($tid, $id, $v, $qty, $actorId) {
            InventorySuiteService::assertPeriodOpen($tid);
            $bom = DB::table('inventory_boms')->where('id', $id)->where('tenant_id', $tid)->first();
            abort_unless($bom, 404, 'BOM not found.');
            $items = DB::table('inventory_bom_items')->where('bom_id', $id)->where('tenant_id', $tid)->get();

            foreach ($items as $it) {
                $need = round((float) $it->quantity_required * $qty, 4);
                $bal = DB::table('inventory_balances')
                    ->where('tenant_id', $tid)
                    ->where('outlet_id', $v['outlet_id'])
                    ->where('product_id', $it->component_product_id)
                    ->whereNull('variant_id')
                    ->lockForUpdate()
                    ->first();
                abort_if(! $bal || (float) $bal->available < $need, 422, "Insufficient stock for component #{$it->component_product_id}.");

                DB::table('inventory_balances')->where('id', $bal->id)->where('tenant_id', $tid)->update([
                    'on_hand' => round((float) $bal->on_hand - $need, 4),
                    'available' => round((float) $bal->available - $need, 4),
                    'updated_at' => now(),
                ]);
                DB::table('inventory_movements')->insert([
                    'tenant_id' => $tid,
                    'outlet_id' => $v['outlet_id'],
                    'product_id' => $it->component_product_id,
                    'quantity_change' => -$need,
                    'quantity' => $need,
                    'movement_type' => 'bom_consumption',
                    'reference_type' => 'inventory_boms',
                    'reference_id' => (string) $id,
                    'created_by' => $actorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $kitBal = DB::table('inventory_balances')->where('tenant_id', $tid)->where('outlet_id', $v['outlet_id'])->where('product_id', $bom->product_id)->whereNull('variant_id')->lockForUpdate()->first();
            if ($kitBal) {
                DB::table('inventory_balances')->where('id', $kitBal->id)->where('tenant_id', $tid)->update([
                    'on_hand' => round((float) $kitBal->on_hand + $qty, 4),
                    'available' => round((float) $kitBal->available + $qty, 4),
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('inventory_balances')->insert([
                    'tenant_id' => $tid,
                    'outlet_id' => $v['outlet_id'],
                    'product_id' => $bom->product_id,
                    'on_hand' => $qty,
                    'reserved' => 0,
                    'available' => $qty,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::table('inventory_movements')->insert([
                'tenant_id' => $tid,
                'outlet_id' => $v['outlet_id'],
                'product_id' => $bom->product_id,
                'quantity_change' => $qty,
                'quantity' => $qty,
                'movement_type' => 'bom_assembly',
                'reference_type' => 'inventory_boms',
                'reference_id' => (string) $id,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['status' => 'success', 'message' => "Assembled {$qty} kit units."], 201);
    }

    // #27 Landed Cost Allocation
    public function listLandedCosts(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_landed_costs')->where('tenant_id', $tid)->orderByDesc('id')->limit(100)->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeLandedCost(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'purchase_order_id' => ['required', 'integer'],
            'freight_amount' => ['sometimes', 'numeric', 'min:0'],
            'customs_amount' => ['sometimes', 'numeric', 'min:0'],
            'shipping_amount' => ['sometimes', 'numeric', 'min:0'],
            'other_amount' => ['sometimes', 'numeric', 'min:0'],
            'allocation_method' => ['sometimes', 'in:value,quantity'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);
        InventorySuiteService::assertOwned('purchase_orders', (int) $v['purchase_order_id'], $tid, 'Purchase order');

        $f = round((float) ($v['freight_amount'] ?? 0), 2);
        $c = round((float) ($v['customs_amount'] ?? 0), 2);
        $s = round((float) ($v['shipping_amount'] ?? 0), 2);
        $o = round((float) ($v['other_amount'] ?? 0), 2);
        $total = round($f + $c + $s + $o, 2);

        $id = DB::table('inventory_landed_costs')->insertGetId([
            'tenant_id' => $tid,
            'purchase_order_id' => $v['purchase_order_id'],
            'freight_amount' => $f,
            'customs_amount' => $c,
            'shipping_amount' => $s,
            'other_amount' => $o,
            'total_landed_cost' => $total,
            'allocation_method' => $v['allocation_method'] ?? 'value',
            'status' => 'recorded',
            'notes' => $v['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Landed cost allocation recorded. Existing inventory balance and batch unit costs are not automatically recalculated.',
            'data' => DB::table('inventory_landed_costs')->where('id', $id)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    // #30 Multi-Currency PO Quote (USD / KHR)
    public function fxQuote(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rawCurrency = $request->query('currency');
        $v = validator([
            'amount' => $request->query('amount') ?? 0,
            'currency' => is_string($rawCurrency) ? strtoupper($rawCurrency) : ($rawCurrency ?? 'USD'),
        ], [
            'amount' => ['required', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'in:USD,KHR'],
        ])->validate();

        $rate = Schema::hasTable('finance_settings')
            ? (float) (DB::table('finance_settings')->where('tenant_id', $tid)->value('exchange_rate_khr') ?? 4100)
            : 4100.0;
        $amount = (float) $v['amount'];
        $currency = $v['currency'];
        $usd = $currency === 'KHR' ? round($amount / max(1, $rate), 2) : round($amount, 2);
        $khr = $currency === 'KHR' ? round($amount, 0) : round($amount * $rate, 0);

        return response()->json(['status' => 'success', 'data' => ['rate_khr' => $rate, 'amount_usd' => $usd, 'amount_khr' => $khr]]);
    }

    // #35 Demand & Seasonality Forecast
    public function demandForecast(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $since = now()->subDays(30)->toDateTimeString();
        $horizon = max(7, min(90, (int) ($request->query('days') ?? 30)));

        $sales = Schema::hasTable('sale_lines') && Schema::hasTable('sales')
            ? DB::table('sale_lines as sl')
                ->join('sales as s', fn ($j) => $j->on('sl.sale_id', '=', 's.id')->where('s.tenant_id', $tid)->where('s.status', 'completed'))
                ->where('sl.tenant_id', $tid)
                ->where('s.created_at', '>=', $since)
                ->groupBy('sl.product_id')
                ->selectRaw('sl.product_id, SUM(sl.quantity) as qty_30d')
                ->pluck('qty_30d', 'product_id')
            : collect();

        $stock = DB::table('inventory_balances as b')
            ->join('outlets as o', fn ($j) => $j->on('b.outlet_id', '=', 'o.id')->where('o.tenant_id', $tid))
            ->where('b.tenant_id', $tid)
            ->groupBy('b.product_id')
            ->selectRaw('b.product_id, SUM(b.available) as avail')
            ->pluck('avail', 'product_id');

        $rows = DB::table('products')->where('tenant_id', $tid)->select(['id', 'sku', 'name', 'min_reorder_point'])->limit(100)->get()->map(function ($p) use ($sales, $stock, $horizon) {
            $sold30 = (float) ($sales->get($p->id) ?? 0);
            $daily = round($sold30 / 30, 2);
            $onHand = round((float) ($stock->get($p->id) ?? 0), 2);
            $daysLeft = $daily > 0 ? (int) floor($onHand / $daily) : null;
            $suggested = max(0, (int) ceil(($daily * $horizon) - $onHand));
            $p->daily_velocity = $daily;
            $p->available_stock = $onHand;
            $p->days_until_stockout = $daysLeft;
            $p->projected_demand = round($daily * $horizon, 2);
            $p->suggested_reorder_qty = $suggested;

            return $p;
        });

        return response()->json(['status' => 'success', 'data' => ['horizon_days' => $horizon, 'items' => $rows]]);
    }

    // #40 Shrinkage & Loss Prevention Analytics
    public function shrinkageAnalytics(Request $request): JsonResponse|StreamedResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_movements as m')
            ->join('products as p', fn ($j) => $j->on('m.product_id', '=', 'p.id')->where('p.tenant_id', $tid))
            ->where('m.tenant_id', $tid)
            ->whereIn('m.movement_type', ['damage', 'loss', 'theft', 'expired', 'write_off', 'spoilage'])
            ->groupBy('m.movement_type', 'p.id', 'p.sku', 'p.name')
            ->selectRaw('m.movement_type as reason, p.sku, p.name, SUM(ABS(m.quantity_change)) as units_lost, SUM(ABS(m.quantity_change) * COALESCE(m.unit_cost, p.cost_price, 0)) as value_lost')
            ->orderByDesc('value_lost')
            ->get()
            ->map(function ($r) {
                $r->units_lost = round((float) $r->units_lost, 2);
                $r->value_lost = round((float) $r->value_lost, 2);

                return $r;
            });

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                if (! $out) {
                    return;
                }
                fwrite($out, "\xEF\xBB\xBF");
                SafeCsv::write($out, ['Reason', 'SKU', 'Product', 'Units Lost', 'Value Lost (USD)']);
                foreach ($rows as $r) {
                    SafeCsv::write($out, [$r->reason, $r->sku, $r->name, (string) $r->units_lost, number_format($r->value_lost, 2, '.', '')]);
                }
                fclose($out);
            }, 'inventory-shrinkage-claim.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->json(['status' => 'success', 'data' => ['total_value_lost' => round($rows->sum('value_lost'), 2), 'rows' => $rows]]);
    }
}
