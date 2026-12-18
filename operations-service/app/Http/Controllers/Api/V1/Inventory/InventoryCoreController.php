<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phase-1 - UOM (#3), Barcodes (#4), Sub-Locations (#6), Batches (#19), Serials (#20), FEFO (#21)
 */

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\Inventory\InventorySuiteService;
use App\Traits\ResolvesTenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryCoreController extends Controller
{
    use ResolvesTenantContext;

    private function tenantInt(Request $request): int
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for inventory operations.');

        return (int) $tid;
    }

    // #3 UOM & Conversions
    public function listUoms(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $uoms = DB::table('inventory_uoms')->where('tenant_id', $tid)->orderBy('code')->get();
        $mappings = DB::table('inventory_product_uoms as m')
            ->join('inventory_uoms as u', fn ($j) => $j->on('m.uom_id', '=', 'u.id')->where('u.tenant_id', $tid))
            ->where('m.tenant_id', $tid)
            ->select(['m.*', 'u.code as uom_code', 'u.name as uom_name'])
            ->get();

        return response()->json(['status' => 'success', 'data' => ['uoms' => $uoms, 'mappings' => $mappings]]);
    }

    public function storeUom(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:80'],
            'is_base' => ['sometimes', 'boolean'],
        ]);
        $code = strtoupper(trim($v['code']));
        abort_if(DB::table('inventory_uoms')->where('tenant_id', $tid)->where('code', $code)->exists(), 422, 'UOM code already exists.');

        $id = DB::table('inventory_uoms')->insertGetId([
            'tenant_id' => $tid,
            'code' => $code,
            'name' => trim($v['name']),
            'is_base' => (bool) ($v['is_base'] ?? false),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_uoms')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function deleteUom(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $deleted = DB::table('inventory_uoms')->where('id', $id)->where('tenant_id', $tid)->delete();
        abort_unless($deleted > 0, 404, 'UOM not found.');

        return response()->json(['status' => 'success', 'message' => 'UOM deleted.']);
    }

    public function convertUom(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'uom_id' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'conversion_factor' => ['sometimes', 'numeric', 'gt:0'],
        ]);
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Product');
        InventorySuiteService::assertOwned('inventory_uoms', (int) $v['uom_id'], $tid, 'UOM');

        if (! empty($v['conversion_factor'])) {
            DB::table('inventory_product_uoms')->insertOrIgnore([
                'tenant_id' => $tid,
                'product_id' => $v['product_id'],
                'uom_id' => $v['uom_id'],
                'conversion_factor' => round((float) $v['conversion_factor'], 4),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('inventory_product_uoms')
                ->where('tenant_id', $tid)
                ->where('product_id', $v['product_id'])
                ->where('uom_id', $v['uom_id'])
                ->update(['conversion_factor' => round((float) $v['conversion_factor'], 4), 'updated_at' => now()]);
        }

        $map = DB::table('inventory_product_uoms')
            ->where('tenant_id', $tid)
            ->where('product_id', $v['product_id'])
            ->where('uom_id', $v['uom_id'])
            ->first();
        $factor = (float) ($map->conversion_factor ?? 1);
        $baseUnits = round((float) $v['quantity'] * $factor, 4);

        return response()->json([
            'status' => 'success',
            'data' => ['input_qty' => (float) $v['quantity'], 'conversion_factor' => $factor, 'base_units' => $baseUnits],
        ]);
    }

    // #4 Barcode & QR Generator
    public function listBarcodes(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_barcodes')
            ->where('tenant_id', $tid)
            ->when($request->query('product_id'), fn ($q, $pid) => $q->where('product_id', (int) $pid))
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function generateBarcode(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'format' => ['required', 'in:EAN13,CODE128,QR'],
            'code' => ['nullable', 'string', 'max:120'],
            'label' => ['nullable', 'string', 'max:160'],
        ]);
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Product');

        $code = trim((string) ($v['code'] ?? ''));
        if ($code === '') {
            $code = match ($v['format']) {
                'EAN13' => InventorySuiteService::generateEan13($tid, (int) $v['product_id']),
                'CODE128' => 'CB-'.$tid.'-'.$v['product_id'].'-'.strtoupper(Str::random(4)),
                'QR' => "cb://item/{$tid}/{$v['product_id']}/".Str::random(6),
            };
        }

        $existing = DB::table('inventory_barcodes')->where('tenant_id', $tid)->where('code', $code)->first();
        if ($existing) {
            abort_if((int) $existing->product_id !== (int) $v['product_id'], 422, 'Barcode is already assigned to a different product.');

            return response()->json(['status' => 'success', 'data' => $existing], 201);
        }

        DB::table('inventory_barcodes')->insertOrIgnore([
            'tenant_id' => $tid,
            'product_id' => $v['product_id'],
            'format' => $v['format'],
            'code' => $code,
            'label' => $v['label'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table('inventory_barcodes')->where('tenant_id', $tid)->where('code', $code)->first();
        abort_if($row && (int) $row->product_id !== (int) $v['product_id'], 422, 'Barcode is already assigned to a different product.');

        return response()->json(['status' => 'success', 'data' => $row], 201);
    }

    // #6 Warehouse Sub-Locations (Zone / Aisle / Rack / Bin)
    public function listLocations(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_locations')
            ->where('tenant_id', $tid)
            ->when($request->query('warehouse_id'), fn ($q, $wid) => $q->where('warehouse_id', (int) $wid))
            ->orderBy('zone')->orderBy('aisle')->orderBy('rack')->orderBy('bin')
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeLocation(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'zone' => ['required', 'string', 'max:18'],
            'aisle' => ['required', 'string', 'max:18'],
            'rack' => ['required', 'string', 'max:18'],
            'bin' => ['required', 'string', 'max:18'],
            'capacity' => ['sometimes', 'integer', 'min:0'],
        ]);
        InventorySuiteService::assertOwned('warehouses', (int) $v['warehouse_id'], $tid, 'Warehouse');

        $code = strtoupper(trim("{$v['zone']}-{$v['aisle']}-{$v['rack']}-{$v['bin']}"));
        abort_if(
            DB::table('inventory_locations')->where('tenant_id', $tid)->where('warehouse_id', $v['warehouse_id'])->where('code', $code)->exists(),
            422,
            'Sub-location code already exists in this warehouse.'
        );

        $id = DB::table('inventory_locations')->insertGetId([
            'tenant_id' => $tid,
            'warehouse_id' => $v['warehouse_id'],
            'zone' => strtoupper(trim($v['zone'])),
            'aisle' => strtoupper(trim($v['aisle'])),
            'rack' => strtoupper(trim($v['rack'])),
            'bin' => strtoupper(trim($v['bin'])),
            'code' => $code,
            'capacity' => (int) ($v['capacity'] ?? 0),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_locations')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function deleteLocation(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $deleted = DB::table('inventory_locations')->where('id', $id)->where('tenant_id', $tid)->delete();
        abort_unless($deleted > 0, 404, 'Location not found.');

        return response()->json(['status' => 'success', 'message' => 'Location deleted.']);
    }

    // #19 Batch & Lot Tracking
    public function listLots(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_batches')
            ->where('tenant_id', $tid)
            ->when($request->query('product_id'), fn ($q, $pid) => $q->where('product_id', (int) $pid))
            ->when($request->query('warehouse_id'), fn ($q, $wid) => $q->where('warehouse_id', (int) $wid))
            ->orderBy('expiry_date')
            ->limit(250)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeLot(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'lot_number' => ['required', 'string', 'max:80'],
            'manufactured_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'supplier_ref' => ['nullable', 'string', 'max:120'],
            'quantity' => ['required', 'numeric', 'min:0'],
            'unit_cost' => ['sometimes', 'numeric', 'min:0'],
        ]);
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Product');
        if (! empty($v['warehouse_id'])) {
            InventorySuiteService::assertOwned('warehouses', (int) $v['warehouse_id'], $tid, 'Warehouse');
        }
        if (! empty($v['location_id'])) {
            InventorySuiteService::assertOwned('inventory_locations', (int) $v['location_id'], $tid, 'Location');
        }

        $lotNumber = trim($v['lot_number']);
        $row = DB::transaction(function () use ($tid, $v, $lotNumber) {
            InventorySuiteService::assertPeriodOpen($tid);
            abort_if(
                DB::table('inventory_batches')
                    ->where('tenant_id', $tid)
                    ->where('product_id', (int) $v['product_id'])
                    ->where('lot_number', $lotNumber)
                    ->exists(),
                422,
                'Batch lot number already exists for this product.'
            );
            $id = DB::table('inventory_batches')->insertGetId([
                'tenant_id' => $tid,
                'product_id' => $v['product_id'],
                'warehouse_id' => $v['warehouse_id'] ?? null,
                'location_id' => $v['location_id'] ?? null,
                'lot_number' => $lotNumber,
                'manufactured_date' => $v['manufactured_date'] ?? null,
                'expiry_date' => $v['expiry_date'] ?? null,
                'supplier_ref' => $v['supplier_ref'] ?? null,
                'quantity' => round((float) $v['quantity'], 4),
                'unit_cost' => round((float) ($v['unit_cost'] ?? 0), 4),
                'is_quarantined' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('inventory_batches')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $row], 201);
    }

    public function updateLot(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'quantity' => ['sometimes', 'numeric', 'min:0'],
            'is_quarantined' => ['sometimes', 'boolean'],
            'location_id' => ['nullable', 'integer'],
        ]);
        $exists = DB::table('inventory_batches')->where('id', $id)->where('tenant_id', $tid)->exists();
        abort_unless($exists, 404, 'Batch lot not found.');
        if (! empty($v['location_id'])) {
            InventorySuiteService::assertOwned('inventory_locations', (int) $v['location_id'], $tid, 'Location');
        }

        DB::transaction(function () use ($tid, $id, $v) {
            InventorySuiteService::assertPeriodOpen($tid);
            if (array_key_exists('quantity', $v)) {
                $v['quantity'] = round((float) $v['quantity'], 4);
            }
            DB::table('inventory_batches')->where('id', $id)->where('tenant_id', $tid)->update(array_merge($v, ['updated_at' => now()]));
        });

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_batches')->where('id', $id)->where('tenant_id', $tid)->first()]);
    }

    // #20 Serial Numbers
    public function listSerials(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $rows = DB::table('inventory_serial_numbers')
            ->where('tenant_id', $tid)
            ->when($request->query('product_id'), fn ($q, $pid) => $q->where('product_id', (int) $pid))
            ->when($request->query('status'), fn ($q, $st) => $q->where('status', $st))
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeSerial(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'serial_number' => ['required', 'string', 'max:120'],
            'warranty_expires_at' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Product');
        if (! empty($v['warehouse_id'])) {
            InventorySuiteService::assertOwned('warehouses', (int) $v['warehouse_id'], $tid, 'Warehouse');
        }
        $sn = trim($v['serial_number']);
        abort_if(DB::table('inventory_serial_numbers')->where('tenant_id', $tid)->where('serial_number', $sn)->exists(), 422, 'Serial number already exists.');

        $id = DB::table('inventory_serial_numbers')->insertGetId([
            'tenant_id' => $tid,
            'product_id' => $v['product_id'],
            'warehouse_id' => $v['warehouse_id'] ?? null,
            'serial_number' => $sn,
            'status' => 'in_stock',
            'warranty_expires_at' => $v['warranty_expires_at'] ?? null,
            'notes' => $v['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_serial_numbers')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function updateSerial(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'status' => ['required', 'in:in_stock,reserved,sold,returned,warranty,scrapped'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);
        $row = DB::table('inventory_serial_numbers')->where('id', $id)->where('tenant_id', $tid)->first();
        abort_unless($row, 404, 'Serial number not found.');
        abort_if($row->status === 'scrapped' && $v['status'] !== 'scrapped', 422, 'Scrapped serial numbers cannot be restored.');

        DB::transaction(function () use ($tid, $id, $v) {
            InventorySuiteService::assertPeriodOpen($tid);
            DB::table('inventory_serial_numbers')->where('id', $id)->where('tenant_id', $tid)->update(array_merge($v, ['updated_at' => now()]));
        });

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_serial_numbers')->where('id', $id)->where('tenant_id', $tid)->first()]);
    }

    // #21 FEFO Picking Suggestion
    public function fefoPick(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'qty' => ['required', 'numeric', 'gt:0'],
        ]);

        $lots = DB::table('inventory_batches')
            ->where('tenant_id', $tid)
            ->where('product_id', (int) $v['product_id'])
            ->where('is_quarantined', false)
            ->where('quantity', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', now()->toDateString()))
            ->when(! empty($v['warehouse_id']), fn ($q) => $q->where('warehouse_id', (int) $v['warehouse_id']))
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END, expiry_date ASC, id ASC')
            ->get();

        $remaining = (float) $v['qty'];
        $picks = [];
        foreach ($lots as $lot) {
            if ($remaining <= 0) {
                break;
            }
            $take = min((float) $lot->quantity, $remaining);
            $picks[] = [
                'batch_id' => $lot->id,
                'lot_number' => $lot->lot_number,
                'expiry_date' => $lot->expiry_date,
                'location_id' => $lot->location_id,
                'pick_qty' => round($take, 4),
            ];
            $remaining = round($remaining - $take, 4);
        }

        return response()->json([
            'status' => 'success',
            'data' => ['picks' => $picks, 'shortfall' => max(0, $remaining)],
        ]);
    }
}
