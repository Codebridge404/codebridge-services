<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phase-5 - ASN (#28), Alerts (#31), RTV (#32), Buffers (#33), Audit (#34), Consignment (#37), Periods (#41), Catalog Push (#42), Webhooks (#43)
 */

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\Inventory\InventorySuiteService;
use App\Traits\ResolvesTenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryGovernanceController extends Controller
{
    use ResolvesTenantContext;

    private function tenantInt(Request $request): int
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for inventory operations.');

        return (int) $tid;
    }

    // #28 Supplier ASNs
    public function listAsns(Request $request): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => DB::table('inventory_asns')->where('tenant_id', $this->tenantInt($request))->orderByDesc('id')->limit(100)->get()]);
    }

    public function storeAsn(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'purchase_order_id' => ['required', 'integer'],
            'carrier' => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'expected_arrival' => ['nullable', 'date_format:Y-m-d'],
        ]);
        InventorySuiteService::assertOwned('purchase_orders', (int) $v['purchase_order_id'], $tid, 'Purchase order');

        $num = 'ASN-'.now()->format('Ym').'-'.strtoupper(Str::random(5));
        $id = DB::table('inventory_asns')->insertGetId([
            'tenant_id' => $tid,
            'purchase_order_id' => $v['purchase_order_id'],
            'asn_number' => $num,
            'carrier' => $v['carrier'] ?? null,
            'tracking_number' => $v['tracking_number'] ?? null,
            'expected_arrival' => $v['expected_arrival'] ?? null,
            'status' => 'acknowledged',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_asns')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function updateAsn(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate(['status' => ['required', 'in:acknowledged,in_transit,arrived,received']]);
        $allowed = [
            'acknowledged' => ['in_transit'],
            'in_transit' => ['arrived'],
            'arrived' => ['received'],
            'received' => [],
        ];

        $row = DB::transaction(function () use ($tid, $id, $v, $allowed) {
            $current = DB::table('inventory_asns')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($current, 404, 'ASN not found.');
            if ($v['status'] !== $current->status) {
                abort_unless(
                    in_array($v['status'], $allowed[$current->status] ?? [], true),
                    422,
                    "Invalid ASN status transition from '{$current->status}' to '{$v['status']}'."
                );
                DB::table('inventory_asns')->where('id', $id)->where('tenant_id', $tid)->update(['status' => $v['status'], 'updated_at' => now()]);
            }

            return DB::table('inventory_asns')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $row]);
    }

    // #31 Telegram & Email Alert Rules
    public function getAlertRules(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        DB::table('inventory_alert_rules')->insertOrIgnore([
            'tenant_id' => $tid,
            'low_stock_threshold' => 10,
            'expiry_warning_days' => 14,
            'is_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_alert_rules')->where('tenant_id', $tid)->first()]);
    }

    public function updateAlertRules(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'telegram_chat_id' => ['nullable', 'string', 'max:80'],
            'alert_email' => ['nullable', 'email', 'max:180'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'expiry_warning_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);
        DB::table('inventory_alert_rules')->insertOrIgnore(['tenant_id' => $tid, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inventory_alert_rules')->where('tenant_id', $tid)->update(array_merge($v, ['updated_at' => now()]));

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_alert_rules')->where('tenant_id', $tid)->first()]);
    }

    // #32 Return to Vendor (RTV)
    public function listRtvs(Request $request): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => DB::table('inventory_rtvs')->where('tenant_id', $this->tenantInt($request))->orderByDesc('id')->limit(100)->get()]);
    }

    public function storeRtv(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'supplier_name' => ['required', 'string', 'max:180'],
            'purchase_order_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:300'],
            'total_amount' => ['required', 'numeric', 'min:0'],
        ]);
        if (! empty($v['purchase_order_id'])) {
            InventorySuiteService::assertOwned('purchase_orders', (int) $v['purchase_order_id'], $tid, 'Purchase order');
        }
        $num = 'RTV-'.now()->format('Ym').'-'.strtoupper(Str::random(5));
        $id = DB::table('inventory_rtvs')->insertGetId([
            'tenant_id' => $tid,
            'supplier_name' => trim($v['supplier_name']),
            'purchase_order_id' => $v['purchase_order_id'] ?? null,
            'rtv_number' => $num,
            'reason' => trim($v['reason']),
            'total_amount' => round((float) $v['total_amount'], 2),
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_rtvs')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function updateRtv(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate(['status' => ['required', 'in:draft,shipped,credited,closed']]);
        $allowed = [
            'draft' => ['shipped'],
            'shipped' => ['credited'],
            'credited' => ['closed'],
            'closed' => [],
        ];

        $row = DB::transaction(function () use ($tid, $id, $v, $allowed) {
            $current = DB::table('inventory_rtvs')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($current, 404, 'RTV not found.');
            if ($v['status'] !== $current->status) {
                abort_unless(
                    in_array($v['status'], $allowed[$current->status] ?? [], true),
                    422,
                    "Invalid RTV status transition from '{$current->status}' to '{$v['status']}'."
                );
                DB::table('inventory_rtvs')->where('id', $id)->where('tenant_id', $tid)->update(['status' => $v['status'], 'updated_at' => now()]);
            }

            return DB::table('inventory_rtvs')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $row]);
    }

    // #33 Omnichannel Safety Buffers
    public function listChannelBuffers(Request $request): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => DB::table('inventory_channel_buffers')->where('tenant_id', $this->tenantInt($request))->orderByDesc('id')->get()]);
    }

    public function upsertChannelBuffer(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'pos_pct' => ['required', 'integer', 'min:0', 'max:100'],
            'safety_stock_units' => ['sometimes', 'integer', 'min:0'],
        ]);
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Product');
        $pos = (int) $v['pos_pct'];
        $ecom = 100 - $pos;

        DB::table('inventory_channel_buffers')->insertOrIgnore([
            'tenant_id' => $tid,
            'product_id' => $v['product_id'],
            'pos_pct' => $pos,
            'ecommerce_pct' => $ecom,
            'safety_stock_units' => (int) ($v['safety_stock_units'] ?? 0),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inventory_channel_buffers')
            ->where('tenant_id', $tid)
            ->where('product_id', $v['product_id'])
            ->update(['pos_pct' => $pos, 'ecommerce_pct' => $ecom, 'safety_stock_units' => (int) ($v['safety_stock_units'] ?? 0), 'updated_at' => now()]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_channel_buffers')->where('tenant_id', $tid)->where('product_id', $v['product_id'])->first()]);
    }

    // #34 Master Data Audit Logs
    public function listAuditLogs(Request $request): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => DB::table('inventory_master_audit_logs')->where('tenant_id', $this->tenantInt($request))->orderByDesc('id')->limit(200)->get()]);
    }

    // #37 Consignment Settlements
    public function listConsignments(Request $request): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => DB::table('inventory_consignment_settlements')->where('tenant_id', $this->tenantInt($request))->orderByDesc('id')->limit(100)->get()]);
    }

    public function storeConsignment(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'supplier_name' => ['required', 'string', 'max:180'],
            'period' => ['required', 'date_format:Y-m'],
            'units_sold' => ['required', 'numeric', 'min:0'],
            'payout_amount' => ['required', 'numeric', 'min:0'],
        ]);
        $id = DB::table('inventory_consignment_settlements')->insertGetId([
            'tenant_id' => $tid,
            'supplier_name' => trim($v['supplier_name']),
            'period' => $v['period'],
            'units_sold' => round((float) $v['units_sold'], 4),
            'payout_amount' => round((float) $v['payout_amount'], 2),
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_consignment_settlements')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    // #41 Month-End Period Locks
    public function listPeriods(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $year = (int) ($request->query('year') ?: now()->year);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_periods')->where('tenant_id', $tid)->where('year', $year)->orderBy('month')->get()]);
    }

    public function closePeriod(Request $request): JsonResponse
    {
        return $this->setPeriod($request, 'closed');
    }

    public function reopenPeriod(Request $request): JsonResponse
    {
        return $this->setPeriod($request, 'open');
    }

    private function setPeriod(Request $request, string $status): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2040'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);
        $actor = $request->user();
        DB::table('inventory_periods')->insertOrIgnore([
            'tenant_id' => $tid,
            'year' => $v['year'],
            'month' => $v['month'],
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inventory_periods')
            ->where('tenant_id', $tid)
            ->where('year', $v['year'])
            ->where('month', $v['month'])
            ->update([
                'status' => $status,
                'closed_by' => $status === 'closed' ? $actor?->id : null,
                'closed_at' => $status === 'closed' ? now() : null,
                'updated_at' => now(),
            ]);

        InventorySuiteService::recordMasterAudit($tid, 'inventory_periods', "{$v['year']}-{$v['month']}", "period.{$status}", $v, $request);

        return response()->json(['status' => 'success', 'data' => DB::table('inventory_periods')->where('tenant_id', $tid)->where('year', $v['year'])->where('month', $v['month'])->first()]);
    }

    // #42 Branch Catalog Push
    public function listCatalogPushes(Request $request): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => DB::table('inventory_catalog_pushes')->where('tenant_id', $this->tenantInt($request))->orderByDesc('id')->limit(100)->get()]);
    }

    public function pushCatalog(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'product_id' => ['required', 'integer'],
            'outlet_ids' => ['required', 'array', 'min:1'],
            'outlet_ids.*' => ['integer'],
            'price_override' => ['nullable', 'numeric', 'min:0'],
            'cost_override' => ['nullable', 'numeric', 'min:0'],
        ]);
        InventorySuiteService::assertOwned('products', (int) $v['product_id'], $tid, 'Product');
        foreach ($v['outlet_ids'] as $oid) {
            InventorySuiteService::assertOwned('outlets', (int) $oid, $tid, 'Outlet');
        }

        $id = DB::table('inventory_catalog_pushes')->insertGetId([
            'tenant_id' => $tid,
            'product_id' => $v['product_id'],
            'outlet_ids' => json_encode(array_values(array_unique(array_map('intval', $v['outlet_ids'])))),
            'price_override' => isset($v['price_override']) ? round((float) $v['price_override'], 2) : null,
            'cost_override' => isset($v['cost_override']) ? round((float) $v['cost_override'], 4) : null,
            'status' => 'recorded',
            'pushed_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        InventorySuiteService::recordMasterAudit($tid, 'products', (string) $v['product_id'], 'catalog.recorded', $v, $request);

        return response()->json([
            'status' => 'success',
            'message' => 'Catalog push recorded for audit. Price and cost overrides are not automatically applied to branch pricing tables.',
            'data' => DB::table('inventory_catalog_pushes')->where('id', $id)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    // #43 Signed Webhooks & Retry Queue
    public function listWebhooks(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $hooks = DB::table('inventory_webhooks')->where('tenant_id', $tid)->select(['id', 'url', 'events', 'is_active', 'created_at'])->orderByDesc('id')->get();
        $deliveries = DB::table('inventory_webhook_deliveries')->where('tenant_id', $tid)->orderByDesc('id')->limit(100)->get();

        return response()->json(['status' => 'success', 'data' => ['webhooks' => $hooks, 'deliveries' => $deliveries]]);
    }

    public function storeWebhook(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'url' => ['required', 'url:https', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'max:80'],
        ]);
        $host = trim((string) parse_url($v['url'], PHP_URL_HOST), '[]');
        $port = parse_url($v['url'], PHP_URL_PORT);
        abort_if($port !== null && (int) $port !== 443, 422, 'Webhook URL must use standard HTTPS port 443.');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [];
        if (empty($ips) && $host !== '') {
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $rec) {
                if (! empty($rec['ip'])) {
                    $ips[] = $rec['ip'];
                }
                if (! empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        abort_if(empty($ips), 422, 'Webhook hostname could not be resolved.');
        foreach ($ips as $ip) {
            abort_if(! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE), 422, 'Webhook URL must not point to a private or reserved network address.');
        }
        $secret = 'whsec_'.Str::random(32);
        $id = DB::table('inventory_webhooks')->insertGetId([
            'tenant_id' => $tid,
            'url' => $v['url'],
            'events' => json_encode(array_values(array_unique($v['events']))),
            'signing_secret' => Crypt::encryptString($secret),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => ['id' => $id, 'url' => $v['url'], 'events' => $v['events'], 'signing_secret' => $secret]], 201);
    }

    public function deleteWebhook(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $deleted = DB::table('inventory_webhooks')->where('id', $id)->where('tenant_id', $tid)->delete();
        abort_unless($deleted > 0, 404, 'Webhook not found.');

        return response()->json(['status' => 'success', 'message' => 'Webhook deleted.']);
    }

    public function retryDelivery(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $updated = DB::transaction(function () use ($tid, $id) {
            $d = DB::table('inventory_webhook_deliveries')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            abort_unless($d, 404, 'Delivery not found.');
            abort_if($d->status !== 'failed', 422, 'Only failed webhook deliveries can be retried.');
            abort_if((int) $d->attempts >= 10, 422, 'Maximum retry attempts reached.');
            DB::table('inventory_webhook_deliveries')->where('id', $id)->where('tenant_id', $tid)->update([
                'status' => 'queued',
                'attempts' => DB::raw('attempts + 1'),
                'last_attempt_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('inventory_webhook_deliveries')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $updated]);
    }
}
