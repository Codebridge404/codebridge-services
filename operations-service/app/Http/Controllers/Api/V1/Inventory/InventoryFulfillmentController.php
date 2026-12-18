<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phase-4 - Offline Sync (#29), Picking/Put-Away (#36), QC Gate (#38), Par-Level Balancer (#39)
 */

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\Inventory\InventorySuiteService;
use App\Traits\ResolvesTenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryFulfillmentController extends Controller
{
    use ResolvesTenantContext;

    private function tenantInt(Request $request): int
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for inventory operations.');

        return (int) $tid;
    }

    // #29 Offline Inventory Sync Queue (Idempotent)
    public function offlineSync(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:100'],
            'events.*.idempotency_key' => ['required', 'string', 'max:120'],
            'events.*.action' => ['required', 'in:scan,count,adjust'],
            'events.*.payload' => ['required', 'array'],
        ]);

        $results = [];
        DB::transaction(function () use ($tid, $v, &$results) {
            foreach ($v['events'] as $ev) {
                $inserted = DB::table('inventory_offline_sync_logs')->insertOrIgnore([
                    'tenant_id' => $tid,
                    'idempotency_key' => $ev['idempotency_key'],
                    'action' => $ev['action'],
                    'payload' => json_encode($ev['payload']),
                    'status' => 'queued',
                    'message' => 'Queued and acknowledged',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $results[] = ['idempotency_key' => $ev['idempotency_key'], 'status' => $inserted ? 'queued' : 'duplicate'];
            }
        });

        return response()->json(['status' => 'success', 'data' => $results], 201);
    }

    // #36 Put-Away & Directed Picking Waves
    public function listPickingWaves(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $waves = DB::table('inventory_picking_waves')->where('tenant_id', $tid)->orderByDesc('id')->limit(100)->get();
        $ids = $waves->pluck('id')->all();
        $items = empty($ids) ? collect() : DB::table('inventory_picking_wave_items')->where('tenant_id', $tid)->whereIn('wave_id', $ids)->get()->groupBy('wave_id');

        return response()->json([
            'status' => 'success',
            'data' => $waves->map(function ($w) use ($items) {
                $w->items = $items->get($w->id, collect())->values();

                return $w;
            }),
        ]);
    }

    public function storePickingWave(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'wave_type' => ['required', 'in:pick,put_away'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.location_id' => ['nullable', 'integer'],
            'items.*.target_qty' => ['required', 'numeric', 'gt:0'],
        ]);
        InventorySuiteService::assertOwned('warehouses', (int) $v['warehouse_id'], $tid, 'Warehouse');
        foreach ($v['items'] as $it) {
            InventorySuiteService::assertOwned('products', (int) $it['product_id'], $tid, 'Product');
            if (! empty($it['location_id'])) {
                InventorySuiteService::assertOwned('inventory_locations', (int) $it['location_id'], $tid, 'Location');
            }
        }

        $wave = DB::transaction(function () use ($tid, $v, $request) {
            $num = strtoupper($v['wave_type'] === 'pick' ? 'PKW' : 'PAW').'-'.now()->format('Ym').'-'.strtoupper(Str::random(5));
            $now = now();
            $id = DB::table('inventory_picking_waves')->insertGetId([
                'tenant_id' => $tid,
                'warehouse_id' => $v['warehouse_id'],
                'wave_number' => $num,
                'wave_type' => $v['wave_type'],
                'status' => 'open',
                'assigned_to' => $request->user()?->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ($v['items'] as $it) {
                DB::table('inventory_picking_wave_items')->insert([
                    'tenant_id' => $tid,
                    'wave_id' => $id,
                    'product_id' => $it['product_id'],
                    'location_id' => $it['location_id'] ?? null,
                    'target_qty' => round((float) $it['target_qty'], 4),
                    'completed_qty' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return DB::table('inventory_picking_waves')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $wave], 201);
    }

    public function updatePutAway(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'status' => ['required', 'in:in_progress,completed,cancelled'],
        ]);
        $updated = DB::transaction(function () use ($tid, $id, $v) {
            $wave = DB::table('inventory_picking_waves')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($wave, 404, 'Wave not found.');
            abort_if(in_array($wave->status, ['completed', 'cancelled'], true), 422, 'Completed or cancelled waves cannot be updated.');

            DB::table('inventory_picking_waves')->where('id', $id)->where('tenant_id', $tid)->update([
                'status' => $v['status'],
                'updated_at' => now(),
            ]);
            if ($v['status'] === 'completed') {
                DB::table('inventory_picking_wave_items')->where('wave_id', $id)->where('tenant_id', $tid)->update([
                    'completed_qty' => DB::raw('target_qty'),
                    'updated_at' => now(),
                ]);
            }

            return DB::table('inventory_picking_waves')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $updated]);
    }

    // #38 QC Inspection & Quarantine Hold Gate
    public function listQcInspections(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_qc_inspections')->where('tenant_id', $tid)->orderByDesc('id')->limit(150)->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeQcInspection(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'batch_id' => ['nullable', 'integer'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'sample_size' => ['sometimes', 'integer', 'min:1'],
            'defect_count' => ['sometimes', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Product');
        if (! empty($v['warehouse_id'])) {
            InventorySuiteService::assertOwned('warehouses', (int) $v['warehouse_id'], $tid, 'Warehouse');
        }
        if (! empty($v['batch_id'])) {
            InventorySuiteService::assertOwned('inventory_batches', (int) $v['batch_id'], $tid, 'Batch');
        }

        $id = DB::table('inventory_qc_inspections')->insertGetId([
            'tenant_id' => $tid,
            'product_id' => $v['product_id'],
            'warehouse_id' => $v['warehouse_id'] ?? null,
            'batch_id' => $v['batch_id'] ?? null,
            'quantity' => round((float) $v['quantity'], 4),
            'sample_size' => (int) ($v['sample_size'] ?? 1),
            'defect_count' => (int) ($v['defect_count'] ?? 0),
            'status' => 'pending_qc',
            'notes' => $v['notes'] ?? null,
            'created_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_qc_inspections')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function decideQcInspection(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'status' => ['required', 'in:passed,quarantined'],
            'defect_count' => ['sometimes', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        $updated = DB::transaction(function () use ($tid, $id, $v, $request) {
            $qc = DB::table('inventory_qc_inspections')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($qc, 404, 'QC inspection not found.');
            abort_if($qc->status !== 'pending_qc', 422, 'QC inspection already finalized.');
            abort_if(! empty($qc->created_by) && $request->user()?->id && (int) $qc->created_by === (int) $request->user()->id, 403, 'Maker-checker violation: you cannot decide your own QC inspection.');

            DB::table('inventory_qc_inspections')->where('id', $id)->where('tenant_id', $tid)->update([
                'status' => $v['status'],
                'defect_count' => (int) ($v['defect_count'] ?? $qc->defect_count),
                'notes' => $v['notes'] ?? $qc->notes,
                'inspected_by' => $request->user()?->id,
                'inspected_at' => now(),
                'updated_at' => now(),
            ]);

            if ($qc->batch_id) {
                DB::table('inventory_batches')->where('id', $qc->batch_id)->where('tenant_id', $tid)->update([
                    'is_quarantined' => $v['status'] === 'quarantined',
                    'updated_at' => now(),
                ]);
            }

            return DB::table('inventory_qc_inspections')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $updated]);
    }

    // #39 Par-Level Matrix & Auto-Replenishment Balancer
    public function listParLevels(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_par_levels')->where('tenant_id', $tid)->orderBy('outlet_id')->orderBy('product_id')->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeParLevel(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'outlet_id' => ['required', 'integer'],
            'product_id' => ['required', 'integer'],
            'min_qty' => ['required', 'numeric', 'min:0'],
            'max_qty' => ['required', 'numeric', 'gte:min_qty'],
        ]);
        InventorySuiteService::assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Product');

        DB::table('inventory_par_levels')->insertOrIgnore([
            'tenant_id' => $tid,
            'outlet_id' => $v['outlet_id'],
            'product_id' => $v['product_id'],
            'min_qty' => round((float) $v['min_qty'], 4),
            'max_qty' => round((float) $v['max_qty'], 4),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inventory_par_levels')
            ->where('tenant_id', $tid)
            ->where('outlet_id', $v['outlet_id'])
            ->where('product_id', $v['product_id'])
            ->update(['min_qty' => round((float) $v['min_qty'], 4), 'max_qty' => round((float) $v['max_qty'], 4), 'updated_at' => now()]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_par_levels')->where('tenant_id', $tid)->where('outlet_id', $v['outlet_id'])->where('product_id', $v['product_id'])->first()], 201);
    }

    public function autoBalance(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $pars = DB::table('inventory_par_levels')->where('tenant_id', $tid)->get();
        $suggestions = [];

        foreach ($pars as $par) {
            $avail = (float) (DB::table('inventory_balances')->where('tenant_id', $tid)->where('outlet_id', $par->outlet_id)->where('product_id', $par->product_id)->value('available') ?? 0);
            if ($avail >= (float) $par->min_qty) {
                continue;
            }
            $need = round((float) $par->max_qty - $avail, 2);
            if ($need <= 0) {
                continue;
            }
            $suggestions[] = [
                'outlet_id' => $par->outlet_id,
                'product_id' => $par->product_id,
                'current_qty' => $avail,
                'min_qty' => (float) $par->min_qty,
                'max_qty' => (float) $par->max_qty,
                'recommended_transfer_qty' => $need,
            ];
        }

        return response()->json(['status' => 'success', 'count' => count($suggestions), 'data' => $suggestions]);
    }
}
