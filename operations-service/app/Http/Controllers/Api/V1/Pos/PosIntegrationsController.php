<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-19
 * Task: POS-Enterprise-Suite (BE #37–#42) - Modifiers, Shift GL/HRM Links, Online Orders, Registers, EAN-13 Scale Barcodes
 */

namespace App\Http\Controllers\Api\V1\Pos;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceLedgerService;
use App\Traits\ResolvesTenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PosIntegrationsController extends Controller
{
    use ResolvesTenantContext;

    private function tenantInt(Request $request): int
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for POS operations.');

        return (int) $tid;
    }

    private function assertOwned(string $table, int $id, int $tenantId, string $label = 'Record'): void
    {
        abort_unless(Schema::hasTable($table), 422, "{$label} table not available.");
        abort_unless(Schema::hasColumn($table, 'tenant_id'), 422, "{$label} is not tenant-scoped.");
        abort_unless(
            DB::table($table)->where('id', $id)->where('tenant_id', $tenantId)->exists(),
            422,
            "{$label} does not belong to this organization."
        );
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    // -------------------------------------------------------------------------
    // BE #37: Product Modifiers (with optional BOM component link)
    // -------------------------------------------------------------------------

    public function listModifiers(Request $request, int $productId): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $product = DB::table('products')->where('id', $productId)->where('tenant_id', $tid)->first();
        if (! $product) {
            return response()->json(['status' => 'error', 'message' => 'Product not found.'], 404);
        }

        $modifiers = DB::table('pos_product_modifiers')
            ->where('tenant_id', $tid)
            ->where('product_id', $productId)
            ->orderBy('group_name')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json(['status' => 'success', 'data' => $modifiers]);
    }

    public function storeModifier(Request $request, int $productId): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $product = DB::table('products')->where('id', $productId)->where('tenant_id', $tid)->first();
        if (! $product) {
            return response()->json(['status' => 'error', 'message' => 'Product not found.'], 404);
        }

        $v = $request->validate([
            'group_name' => ['required', 'string', 'max:80'],
            'option_name' => ['required', 'string', 'max:120'],
            'price_delta' => ['nullable', 'numeric'],
            'component_product_id' => ['nullable', 'integer'],
            'component_qty' => ['nullable', 'numeric', 'min:0'],
            'selection_type' => ['nullable', 'in:single,multiple'],
            'is_required' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (! empty($v['component_product_id'])) {
            $this->assertOwned('products', (int) $v['component_product_id'], $tid, 'Component product');
        }

        $now = now();
        $id = DB::table('pos_product_modifiers')->insertGetId([
            'tenant_id' => $tid,
            'product_id' => $productId,
            'group_name' => trim($v['group_name']),
            'option_name' => trim($v['option_name']),
            'price_delta' => round((float) ($v['price_delta'] ?? 0), 2),
            'component_product_id' => $v['component_product_id'] ?? null,
            'component_qty' => round((float) ($v['component_qty'] ?? 0), 4),
            'selection_type' => $v['selection_type'] ?? 'single',
            'is_required' => (bool) ($v['is_required'] ?? false),
            'is_default' => (bool) ($v['is_default'] ?? false),
            'sort_order' => (int) ($v['sort_order'] ?? 0),
            'is_active' => (bool) ($v['is_active'] ?? true),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('pos_product_modifiers')->where('id', $id)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    // -------------------------------------------------------------------------
    // BE #38 & #39: Shift GL & HRM Commission Links
    // -------------------------------------------------------------------------

    public function listShiftLinks(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $query = DB::table('pos_shift_links')->where('tenant_id', $tid);

        if ($request->filled('shift_id')) {
            $query->where('shift_id', (int) $request->query('shift_id'));
        }
        if ($request->filled('employee_user_id')) {
            $query->where('employee_user_id', (int) $request->query('employee_user_id'));
        }
        if ($request->filled('gl_status')) {
            $query->where('gl_status', (string) $request->query('gl_status'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('synced_at')->limit(200)->get(),
        ]);
    }

    public function syncShiftLink(Request $request, int $shiftId): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $shift = DB::table('shifts')->where('id', $shiftId)->where('tenant_id', $tid)->first();
        if (! $shift) {
            return response()->json(['status' => 'error', 'message' => 'Shift not found.'], 404);
        }

        $salesAgg = DB::table('sales')
            ->where('tenant_id', $tid)
            ->where('shift_id', $shiftId)
            ->where('status', 'completed')
            ->selectRaw('COALESCE(SUM(grand_total), 0) as total_sales, COALESCE(SUM(tax_total), 0) as total_tax')
            ->first();

        $tipsAgg = DB::table('pos_tips')
            ->where('tenant_id', $tid)
            ->where('shift_id', $shiftId)
            ->selectRaw('COALESCE(SUM(tip_amount + service_charge), 0) as total_tips')
            ->first();

        $totalSales = round((float) ($salesAgg->total_sales ?? 0), 2);
        $totalTax = round((float) ($salesAgg->total_tax ?? 0), 2);
        $totalTips = round((float) ($tipsAgg->total_tips ?? 0), 2);
        $commissionRate = round((float) ($v['commission_rate'] ?? 0), 2);
        $commissionAmount = round($totalSales * ($commissionRate / 100), 2);
        $userId = $request->user()?->id;
        $userName = $request->user()?->name;

        $link = DB::transaction(function () use ($tid, $shiftId, $shift, $totalSales, $totalTax, $totalTips, $commissionRate, $commissionAmount, $v, $userId, $userName) {
            $existing = DB::table('pos_shift_links')
                ->where('tenant_id', $tid)
                ->where('shift_id', $shiftId)
                ->lockForUpdate()
                ->first();

            $glJournalId = $existing->gl_journal_id ?? null;
            $glStatus = $existing->gl_status ?? 'pending';

            $hasFinance = Schema::hasTable('finance_journals') && Schema::hasTable('finance_accounts');
            if ($hasFinance && $totalSales > 0 && ! $glJournalId) {
                $cashAcc = DB::table('finance_accounts')->where('tenant_id', $tid)->where('code', '1010')->value('id');
                $revAcc = DB::table('finance_accounts')->where('tenant_id', $tid)->where('code', '4000')->value('id');
                if ($cashAcc && $revAcc) {
                    $taxAcc = $totalTax > 0
                        ? DB::table('finance_accounts')->where('tenant_id', $tid)->where('code', '2100')->value('id')
                        : null;
                    $netSales = ($taxAcc && $totalTax > 0 && $totalSales >= $totalTax)
                        ? round($totalSales - $totalTax, 2)
                        : $totalSales;

                    $lines = [
                        ['account_id' => (int) $cashAcc, 'description' => "POS Shift #{$shiftId} takings", 'debit' => $totalSales, 'credit' => 0, 'outlet_id' => $shift->outlet_id ?? null],
                        ['account_id' => (int) $revAcc, 'description' => "POS Shift #{$shiftId} sales revenue", 'debit' => 0, 'credit' => $netSales, 'outlet_id' => $shift->outlet_id ?? null],
                    ];
                    if ($taxAcc && $totalTax > 0 && $totalSales >= $totalTax) {
                        $lines[] = ['account_id' => (int) $taxAcc, 'description' => "POS Shift #{$shiftId} output VAT", 'debit' => 0, 'credit' => $totalTax, 'outlet_id' => $shift->outlet_id ?? null];
                    }

                    $journal = FinanceLedgerService::createJournal(
                        (string) $tid,
                        [
                            'entry_date' => now()->toDateString(),
                            'reference' => "SHIFT-{$shiftId}",
                            'description' => "POS Shift #{$shiftId} automated GL posting",
                            'outlet_id' => $shift->outlet_id ?? null,
                            'source_type' => 'pos_shift',
                            'source_id' => (string) $shiftId,
                            'idempotency_key' => "pos-shift-link-{$tid}-{$shiftId}",
                        ],
                        $lines,
                        true,
                        $userId,
                        $userName
                    );

                    $glJournalId = $journal->id ?? null;
                    $glStatus = $glJournalId ? 'posted' : 'pending';
                } else {
                    $glStatus = 'pending_coa';
                }
            } elseif (! $glJournalId) {
                $glStatus = $totalSales > 0 ? 'pending_gl' : 'no_sales';
            }

            $now = now();
            $payload = [
                'outlet_id' => $shift->outlet_id ?? null,
                'employee_user_id' => $shift->user_id ?? null,
                'total_sales' => $totalSales,
                'total_tips' => $totalTips,
                'total_tax' => $totalTax,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
                'gl_journal_id' => $glJournalId,
                'gl_status' => $glStatus,
                'hrm_status' => 'synced',
                'synced_at' => $now,
                'synced_by' => $userId,
                'notes' => isset($v['notes']) ? trim($v['notes']) : ($existing->notes ?? null),
                'updated_at' => $now,
            ];

            if ($existing) {
                DB::table('pos_shift_links')->where('id', $existing->id)->where('tenant_id', $tid)->update($payload);
                $linkId = $existing->id;
            } else {
                $linkId = DB::table('pos_shift_links')->insertGetId(array_merge($payload, [
                    'tenant_id' => $tid,
                    'shift_id' => $shiftId,
                    'created_at' => $now,
                ]));
            }

            return DB::table('pos_shift_links')->where('id', $linkId)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $link]);
    }

    // -------------------------------------------------------------------------
    // BE #40: Online Orders Inbox & KDS Dispatch
    // -------------------------------------------------------------------------

    public function listOnlineOrders(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $perPage = max(1, min(100, (int) $request->query('per_page', 50)));

        $query = DB::table('online_orders')
            ->where('tenant_id', $tid)
            ->orderByDesc('created_at');

        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('fulfillment_status', (string) $request->query('status'));
        }

        $paginator = $query->paginate($perPage);
        $orders = collect($paginator->items());
        $orderIds = $orders->pluck('id')->all();

        $linesMap = empty($orderIds)
            ? collect()
            : DB::table('online_order_lines')
                ->whereIn('online_order_id', $orderIds)
                ->where(function ($q) use ($tid) {
                    $q->where('tenant_id', $tid)->orWhereNull('tenant_id');
                })
                ->get()
                ->groupBy('online_order_id');

        $data = $orders->map(function ($order) use ($linesMap) {
            $order->lines = ($linesMap[$order->id] ?? collect())->values();

            return $order;
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function dispatchOnlineOrder(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'status' => ['required', 'in:accept,accepted,preparing,ready,dispatched,completed,cancelled'],
            'outlet_id' => ['nullable', 'integer'],
            'station' => ['nullable', 'string', 'max:50'],
        ]);

        if (! empty($v['outlet_id'])) {
            $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        }

        $normalizedStatus = $v['status'] === 'accept' ? 'accepted' : $v['status'];

        $result = DB::transaction(function () use ($tid, $id, $normalizedStatus, $v) {
            $order = DB::table('online_orders')
                ->where('id', $id)
                ->where('tenant_id', $tid)
                ->lockForUpdate()
                ->first();

            if (! $order) {
                return ['error' => 'Online order not found.', 'status' => 404];
            }

            $now = now();
            DB::table('online_orders')
                ->where('id', $id)
                ->where('tenant_id', $tid)
                ->update([
                    'fulfillment_status' => $normalizedStatus,
                    'updated_at' => $now,
                ]);

            $kdsTicketId = null;
            if ($normalizedStatus === 'accepted' && Schema::hasTable('kds_tickets')) {
                $ticketNumber = 'ONL-'.$order->id;
                $existingTicket = DB::table('kds_tickets')
                    ->where('tenant_id', $tid)
                    ->where('ticket_number', $ticketNumber)
                    ->first();

                if ($existingTicket) {
                    $kdsTicketId = $existingTicket->id;
                } else {
                    $lines = DB::table('online_order_lines')
                        ->where('online_order_id', $order->id)
                        ->get()
                        ->map(fn ($l) => [
                            'product_id' => $l->product_id,
                            'name' => $l->product_name,
                            'quantity' => (float) $l->quantity,
                        ])
                        ->values()
                        ->all();

                    $ticketData = [
                        'ticket_number' => $ticketNumber,
                        'order_type' => $order->delivery_type ?? 'delivery',
                        'table_name' => $order->order_number ?? null,
                        'items' => json_encode($lines),
                        'status' => 'pending',
                        'prep_time_minutes' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    if (Schema::hasColumn('kds_tickets', 'tenant_id')) {
                        $ticketData['tenant_id'] = $tid;
                    }
                    if (Schema::hasColumn('kds_tickets', 'outlet_id')) {
                        $ticketData['outlet_id'] = $v['outlet_id'] ?? null;
                    }
                    if (Schema::hasColumn('kds_tickets', 'station')) {
                        $ticketData['station'] = isset($v['station']) ? strtolower(trim($v['station'])) : 'all';
                    }

                    $kdsTicketId = DB::table('kds_tickets')->insertGetId($ticketData);
                }
            }

            return [
                'status' => 200,
                'data' => [
                    'order_id' => $id,
                    'order_number' => $order->order_number ?? null,
                    'fulfillment_status' => $normalizedStatus,
                    'kds_ticket_id' => $kdsTicketId,
                ],
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['status' => 'error', 'message' => $result['error']], $result['status']);
        }

        return response()->json(['status' => 'success', 'data' => $result['data']]);
    }

    // -------------------------------------------------------------------------
    // BE #41: POS Registers & Active Shift Lookup
    // -------------------------------------------------------------------------

    public function listRegisters(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $hasRegTenant = Schema::hasColumn('registers', 'tenant_id');

        $query = DB::table('registers as r')
            ->join('outlets as o', 'r.outlet_id', '=', 'o.id')
            ->where(function ($q) use ($tid, $hasRegTenant) {
                $q->where('o.tenant_id', $tid);
                if ($hasRegTenant) {
                    $q->orWhere('r.tenant_id', $tid);
                }
            });

        if ($request->filled('outlet_id')) {
            $query->where('r.outlet_id', (int) $request->query('outlet_id'));
        }

        $registers = $query
            ->select([
                'r.id', 'r.outlet_id', 'r.name', 'r.code', 'r.is_active',
                'r.created_at', 'r.updated_at', 'o.name as outlet_name',
            ])
            ->orderBy('o.name')
            ->orderBy('r.code')
            ->get();

        $registerIds = $registers->pluck('id')->all();
        $openShifts = empty($registerIds)
            ? collect()
            : DB::table('shifts')
                ->where('tenant_id', $tid)
                ->where('status', 'open')
                ->whereIn('register_id', $registerIds)
                ->orderByDesc('opened_at')
                ->get()
                ->keyBy('register_id');

        $data = $registers->map(function ($reg) use ($openShifts) {
            $shift = $openShifts[$reg->id] ?? null;
            $reg->active_shift_id = $shift?->id;
            $reg->active_cashier_id = $shift?->user_id;

            return $reg;
        })->values();

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function storeRegister(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'outlet_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:60'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        $code = strtoupper(trim($v['code']));

        $dup = DB::table('registers')
            ->where('outlet_id', (int) $v['outlet_id'])
            ->whereRaw('UPPER(code) = ?', [$code])
            ->exists();
        if ($dup) {
            return response()->json([
                'status' => 'error',
                'message' => 'A register with this code already exists for this outlet.',
            ], 422);
        }

        $now = now();
        $row = [
            'outlet_id' => (int) $v['outlet_id'],
            'name' => trim($v['name']),
            'code' => $code,
            'is_active' => (bool) ($v['is_active'] ?? true),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('registers', 'tenant_id')) {
            $row['tenant_id'] = $tid;
        }

        $id = DB::table('registers')->insertGetId($row);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('registers')->where('id', $id)->first(),
        ], 201);
    }

    public function updateRegister(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $hasRegTenant = Schema::hasColumn('registers', 'tenant_id');

        $existing = DB::table('registers as r')
            ->join('outlets as o', 'r.outlet_id', '=', 'o.id')
            ->where('r.id', $id)
            ->where(function ($q) use ($tid, $hasRegTenant) {
                $q->where('o.tenant_id', $tid);
                if ($hasRegTenant) {
                    $q->orWhere('r.tenant_id', $tid);
                }
            })
            ->select('r.*')
            ->first();

        if (! $existing) {
            return response()->json(['status' => 'error', 'message' => 'Register not found.'], 404);
        }

        $v = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:60'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $updates = ['updated_at' => now()];
        if (array_key_exists('name', $v) && $v['name'] !== null) {
            $updates['name'] = trim($v['name']);
        }
        if (array_key_exists('code', $v) && $v['code'] !== null) {
            $code = strtoupper(trim($v['code']));
            $dup = DB::table('registers')
                ->where('outlet_id', $existing->outlet_id)
                ->where('id', '!=', $id)
                ->whereRaw('UPPER(code) = ?', [$code])
                ->exists();
            if ($dup) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'A register with this code already exists for this outlet.',
                ], 422);
            }
            $updates['code'] = $code;
        }
        if (array_key_exists('is_active', $v)) {
            $updates['is_active'] = (bool) $v['is_active'];
        }

        DB::table('registers')->where('id', $id)->update($updates);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('registers')->where('id', $id)->first(),
        ]);
    }

    // -------------------------------------------------------------------------
    // BE #42: EAN-13 Variable-Weight / Scale Barcode Lookup
    // -------------------------------------------------------------------------

    public function lookupBarcode(Request $request, string $code): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $clean = trim($code);

        $isVariableWeight = (bool) preg_match('/^20\d{11}$/', $clean);
        $skuPrefix = $isVariableWeight ? substr($clean, 2, 5) : null;
        $weightKg = $isVariableWeight ? round(((int) substr($clean, 7, 5)) / 1000, 3) : null;

        // 1. Exact barcode match on products
        $product = DB::table('products')
            ->where('tenant_id', $tid)
            ->where('is_active', true)
            ->where('barcode', $clean)
            ->select(['id', 'tenant_id', 'category_id', 'name', 'sku', 'barcode', 'selling_price', 'image_url'])
            ->first();

        // 2. Exact match in inventory_barcodes if table exists
        if (! $product && Schema::hasTable('inventory_barcodes')) {
            $product = DB::table('inventory_barcodes as ib')
                ->join('products as p', 'ib.product_id', '=', 'p.id')
                ->where('ib.tenant_id', $tid)
                ->where('ib.code', $clean)
                ->where('p.tenant_id', $tid)
                ->where('p.is_active', true)
                ->select(['p.id', 'p.tenant_id', 'p.category_id', 'p.name', 'p.sku', 'ib.code as barcode', 'p.selling_price', 'p.image_url'])
                ->first();
        }

        // 3. Variable-weight SKU prefix match
        if (! $product && $isVariableWeight && $skuPrefix !== null) {
            $escapedPrefix = $this->escapeLike($skuPrefix);
            $product = DB::table('products')
                ->where('tenant_id', $tid)
                ->where('is_active', true)
                ->where(function ($q) use ($skuPrefix, $escapedPrefix) {
                    $q->where('sku', $skuPrefix)
                        ->orWhere('barcode', $skuPrefix)
                        ->orWhere('sku', 'like', $escapedPrefix.'%');
                })
                ->select(['id', 'tenant_id', 'category_id', 'name', 'sku', 'barcode', 'selling_price', 'image_url'])
                ->first();
        }

        // 4. Fallback exact SKU match
        if (! $product) {
            $product = DB::table('products')
                ->where('tenant_id', $tid)
                ->where('is_active', true)
                ->where('sku', $clean)
                ->select(['id', 'tenant_id', 'category_id', 'name', 'sku', 'barcode', 'selling_price', 'image_url'])
                ->first();
        }

        if (! $product && ! $isVariableWeight) {
            return response()->json([
                'status' => 'error',
                'message' => "No product found matching barcode {$clean}.",
            ], 404);
        }

        $embeddedPrice = ($isVariableWeight && $product && $weightKg !== null)
            ? round((float) $product->selling_price * $weightKg, 2)
            : null;

        return response()->json([
            'status' => 'success',
            'data' => [
                'barcode' => $clean,
                'is_variable_weight' => $isVariableWeight,
                'sku_prefix' => $skuPrefix,
                'weight_kg' => $weightKg,
                'embedded_price' => $embeddedPrice,
                'product' => $product,
            ],
        ]);
    }
}
