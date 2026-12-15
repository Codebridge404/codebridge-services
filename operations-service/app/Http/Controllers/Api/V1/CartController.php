<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\TenantAuthorizationService;
use App\Traits\ResolvesTenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * [BD-0091] Active POS Cart State, Line Item Hold & Retrieval Engine Controller
 *
 * @ticket BD-0091
 * @component operations-service
 * @file codebridge-services/operations-service/app/Http/Controllers/Api/V1/CartController.php
 * @related-model DB table pos_carts, App\Models\Product
 * @entry-point CartController::getCart(), addItem(), updateItem(), removeItem(), parkCart(), restoreCart()
 * @routes
 *  - GET  /api/v1/cart
 *  - POST /api/v1/cart/items
 *  - PUT  /api/v1/cart/items/{id}
 *  - DELETE /api/v1/cart/items/{id}
 *  - POST /api/v1/cart/park
 *  - POST /api/v1/cart/restore
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * Step 1 (Register Session Scoping): Scopes cart state to specific cashier terminal, shift, and outlet.
 * Step 2 (Item Addition & Quantity Math): Adds products to cart, validates stock levels, and applies line modifiers.
 * Step 3 (Pricing & Tax Calculation): Recalculates subtotal, discounts, and applicable VAT/sales taxes in real-time.
 * Step 4 (Cart Park / Hold): Saves suspended cart with table or customer tag for later recall by cashier.
 * Step 5 (Cart Resumption & Clear): Restores held cart back to active POS terminal or flushes upon completed order.
 */
class CartController extends Controller
{
    use ResolvesTenantContext;

    private function resolveScopedCartCacheKey(Request $request, int $outletId): array
    {
        $tenantId = $this->getTenantId($request, true);
        $isSuperAdminAll = ($tenantId === 'all' && TenantAuthorizationService::hasPlatformSuperAdminRole($request->user()));

        if (!$isSuperAdminAll) {
            $outlet = DB::table('outlets')->where('id', $outletId)->first();
            if ($outlet && $outlet->tenant_id !== null && (string) $outlet->tenant_id !== (string) $tenantId) {
                abort(403, 'Unauthorized: Outlet belongs to another organization.');
            }
        }

        $scopeKey = $tenantId === 'all' ? 'global' : $tenantId;

        return [$tenantId === 'all' ? null : $tenantId, "pos_held_carts_tenant_{$scopeKey}_outlet_{$outletId}"];
    }

    public function hold(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.name' => 'required|string|max:255',
            'items.*.price' => 'required|numeric|min:0',
            'items.*.qty' => 'required|integer|min:1',
            'customer_name' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:1000',
            'outlet_id' => 'nullable|integer',
        ]);

        $outletId = (int) ($validated['outlet_id'] ?? $request->user()?->outlet_id ?? 1);
        [$scopedTenantId, $cacheKey] = $this->resolveScopedCartCacheKey($request, $outletId);

        $holdCode = 'HOLD-'.Str::upper((string) Str::ulid());

        $newCart = [
            'id' => $holdCode,
            'tenant_id' => $scopedTenantId,
            'outlet_id' => $outletId,
            'user_name' => $request->user()->name ?? 'Cashier',
            'customer_name' => $validated['customer_name'] ?? 'Walk-in Customer',
            'note' => $validated['note'] ?? '',
            'items' => $validated['items'],
            'total_items' => array_sum(array_column($validated['items'], 'qty')),
            'held_at' => now()->toIso8601String(),
        ];

        DB::table('pos_held_carts')->where('scope', $cacheKey)->where('expires_at', '<=', now())->delete();
        DB::table('pos_held_carts')->insert([
            'id' => $holdCode, 'scope' => $cacheKey, 'payload' => json_encode($newCart), 'expires_at' => now()->addDays(7),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Cart held successfully with code {$holdCode}.",
            'data' => $newCart,
        ], 201);
    }

    public function held(Request $request)
    {
        $outletId = (int) $request->query('outlet_id', $request->user()?->outlet_id ?? 1);
        [, $scope] = $this->resolveScopedCartCacheKey($request, $outletId);
        $this->importLegacyCarts($scope);
        $carts = DB::table('pos_held_carts')->where('scope', $scope)->where('expires_at', '>', now())
            ->pluck('payload')->map(fn ($payload) => json_decode($payload, true))->all();

        return response()->json(['status' => 'success', 'data' => $carts]);
    }

    public function resume(Request $request, $id)
    {
        $outletId = (int) $request->query('outlet_id', $request->user()?->outlet_id ?? 1);
        [, $scope] = $this->resolveScopedCartCacheKey($request, $outletId);
        $this->importLegacyCarts($scope);
        $cart = DB::transaction(function () use ($scope, $id) {
            $row = DB::table('pos_held_carts')->where('scope', $scope)->where('id', $id)
                ->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($row) {
                DB::table('pos_held_carts')->where('scope', $scope)->where('id', $row->id)->delete();
            }

            return $row ? json_decode($row->payload, true) : null;
        }, 3);
        if (! $cart) {
            return response()->json(['status' => 'error', 'message' => 'Held cart not found or already resumed.'], 404);
        }

        return response()->json(['status' => 'success', 'message' => 'Cart resumed successfully.', 'data' => $cart]);
    }

    public function destroy(Request $request, $id)
    {
        $outletId = (int) $request->query('outlet_id', $request->user()?->outlet_id ?? 1);
        [, $scope] = $this->resolveScopedCartCacheKey($request, $outletId);
        $this->importLegacyCarts($scope);
        DB::table('pos_held_carts')->where('scope', $scope)->where('id', $id)->delete();

        return response()->json(['status' => 'success', 'message' => 'Held cart discarded.']);
    }

    private function importLegacyCarts(string $scope): void
    {
        try {
            Cache::lock($scope.':legacy-import', 10)->block(3, function () use ($scope) {
                $carts = Cache::get($scope, []);
                if ($carts === []) {
                    return;
                }
                foreach ($carts as $id => $cart) {
                    DB::table('pos_held_carts')->insertOrIgnore([
                        'id' => $id, 'scope' => $scope, 'payload' => json_encode($cart),
                        'expires_at' => now()->parse($cart['held_at'])->addDays(7),
                    ]);
                }
                Cache::forget($scope);
            });
        } catch (\Throwable $error) {
            report($error);
        }
    }
}
