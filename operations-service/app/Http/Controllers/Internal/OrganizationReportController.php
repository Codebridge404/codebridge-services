<?php

namespace App\Http\Controllers\Internal;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OrganizationReportController
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tenant_id' => ['required', 'integer', 'min:1'],
            'report_type' => ['required', 'in:executive_kpi,sales_summary,inventory_alerts'],
            'from' => ['required', 'date_format:Y-m-d H:i:s'],
            'until' => ['required', 'date_format:Y-m-d H:i:s', 'after:from'],
            'outlet_uuids' => ['present', 'array', 'list'],
            'outlet_uuids.*' => ['required', 'uuid', 'distinct'],
        ]);
        $tenant = (int) $data['tenant_id'];
        $outlets = [];
        if ($data['outlet_uuids']) {
            $outlets = DB::table('outlets')->where('tenant_id', $tenant)
                ->whereIn('uuid', $data['outlet_uuids'])->pluck('id')->all();
            abort_unless(count($outlets) === count($data['outlet_uuids']), 422, 'Outlet mapping is incomplete.');
        }

        $summary = [];
        if ($data['report_type'] !== 'inventory_alerts') {
            $summary['sales'] = DB::table('sales')->where('tenant_id', $tenant)
                ->when($outlets, fn ($q) => $q->whereIn('outlet_id', $outlets))
                ->where('status', 'completed')->where('created_at', '>=', $data['from'])->where('created_at', '<', $data['until'])
                ->groupBy('currency')->orderBy('currency')
                ->selectRaw('currency, COUNT(*) as transactions, SUM(grand_total) as revenue, SUM(discount_total) as discounts')
                ->get();
        }
        if ($data['report_type'] !== 'sales_summary') {
            $stock = DB::table('inventory_balances')->where('tenant_id', $tenant)
                ->when($outlets, fn ($q) => $q->whereIn('outlet_id', $outlets))
                ->groupBy('product_id')->selectRaw('product_id, SUM(on_hand) as quantity');
            $alerts = DB::table('products as p')->where('p.tenant_id', $tenant)->where('p.is_active', true)
                ->leftJoinSub($stock, 's', 's.product_id', '=', 'p.id')
                ->whereRaw('COALESCE(s.quantity, 0) <= p.min_reorder_point');
            $summary['low_stock_count'] = $alerts->count();
            $summary['low_stock'] = $alerts->selectRaw('p.sku, COALESCE(s.quantity, 0) as quantity, p.min_reorder_point as threshold')
                ->orderBy('quantity')->orderBy('p.id')->limit(25)->get();
        }

        return response()->json(['status' => 'success', 'tenant_id' => $tenant, 'data' => $summary]);
    }
}
