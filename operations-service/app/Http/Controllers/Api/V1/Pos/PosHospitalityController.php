<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-19
 * Task: POS-Enterprise-Suite (BE #26–#29) - Hospitality: Tips, Reservations, KDS Routing, Time-Based Promotions
 */

namespace App\Http\Controllers\Api\V1\Pos;

use App\Http\Controllers\Controller;
use App\Services\AuthServiceClient;
use App\Traits\ResolvesTenantContext;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PosHospitalityController extends Controller
{
    use ResolvesTenantContext;

    private const RESERVATION_TRANSITIONS = [
        'pending' => ['confirmed', 'seated', 'cancelled', 'no_show'],
        'confirmed' => ['seated', 'cancelled', 'no_show'],
        'seated' => ['completed'],
        'completed' => [],
        'cancelled' => [],
        'no_show' => [],
    ];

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

    // -------------------------------------------------------------------------
    // BE #26: Tips & Service Charges
    // -------------------------------------------------------------------------

    public function storeTip(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'sale_id' => ['nullable', 'integer'],
            'shift_id' => ['nullable', 'integer'],
            'outlet_id' => ['nullable', 'integer'],
            'waitstaff_id' => ['nullable', 'integer'],
            'waitstaff_name' => ['nullable', 'string', 'max:120'],
            'tip_amount' => ['nullable', 'numeric', 'min:0'],
            'service_charge' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:10'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'signature_data' => ['nullable', 'string', 'max:50000'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        if (isset($v['waitstaff_id'])) {
            abort_unless(app(AuthServiceClient::class)->activeWaitstaff(
                $v['waitstaff_id'], $tid, $request->bearerToken(), $request->header('X-App-Key')
            ), 422, 'Choose active staff from this organization.');
        }
        if (isset($v['signature_data'])) {
            $valid = preg_match('~\Adata:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)\z~', $v['signature_data'], $matches);
            $bytes = $valid ? base64_decode($matches[2], true) : false;
            $image = $bytes ? @getimagesizefromstring($bytes) : false;
            abort_unless($image && $image['mime'] === 'image/'.$matches[1] && $image[0] <= 4096 && $image[1] <= 4096,
                422, 'Use a PNG or JPEG signature.');
        }

        $tipAmount = round((float) ($v['tip_amount'] ?? 0), 2);
        $serviceCharge = round((float) ($v['service_charge'] ?? 0), 2);
        if ($tipAmount <= 0 && $serviceCharge <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Either tip_amount or service_charge must be greater than 0.',
            ], 422);
        }

        if (! empty($v['sale_id'])) {
            $this->assertOwned('sales', (int) $v['sale_id'], $tid, 'Sale');
        }
        if (! empty($v['shift_id'])) {
            $this->assertOwned('shifts', (int) $v['shift_id'], $tid, 'Shift');
        }
        if (! empty($v['outlet_id'])) {
            $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        }

        $now = now();
        $id = DB::table('pos_tips')->insertGetId([
            'tenant_id' => $tid,
            'sale_id' => $v['sale_id'] ?? null,
            'shift_id' => $v['shift_id'] ?? null,
            'outlet_id' => $v['outlet_id'] ?? null,
            'waitstaff_id' => $v['waitstaff_id'] ?? null,
            'waitstaff_name' => isset($v['waitstaff_name']) ? trim($v['waitstaff_name']) : null,
            'tip_amount' => $tipAmount,
            'service_charge' => $serviceCharge,
            'currency' => strtoupper(trim((string) ($v['currency'] ?? 'USD'))),
            'payment_method' => strtolower(trim((string) ($v['payment_method'] ?? 'card'))),
            'signature_data' => $v['signature_data'] ?? null,
            'notes' => isset($v['notes']) ? trim($v['notes']) : null,
            'recorded_by' => $request->user()?->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('pos_tips')->where('id', $id)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    public function tipsSummary(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'shift_id' => ['nullable', 'integer'],
            'outlet_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $baseQuery = DB::table('pos_tips')->where('tenant_id', $tid);
        if (! empty($v['shift_id'])) {
            $baseQuery->where('shift_id', (int) $v['shift_id']);
        }
        if (! empty($v['outlet_id'])) {
            $baseQuery->where('outlet_id', (int) $v['outlet_id']);
        }
        if (! empty($v['from'])) {
            $baseQuery->where('created_at', '>=', Carbon::parse($v['from'])->startOfDay());
        }
        if (! empty($v['to'])) {
            $baseQuery->where('created_at', '<=', Carbon::parse($v['to'])->endOfDay());
        }

        $totals = (clone $baseQuery)
            ->selectRaw('COALESCE(SUM(tip_amount), 0) as total_tips, COALESCE(SUM(service_charge), 0) as total_service_charge, COUNT(*) as transaction_count')
            ->first();

        $totalTips = round((float) ($totals->total_tips ?? 0), 2);
        $totalServiceCharge = round((float) ($totals->total_service_charge ?? 0), 2);

        $pooling = (clone $baseQuery)
            ->selectRaw('waitstaff_id, waitstaff_name, COALESCE(SUM(tip_amount), 0) as tip_total, COALESCE(SUM(service_charge), 0) as service_charge_total, COUNT(*) as count')
            ->groupBy('waitstaff_id', 'waitstaff_name')
            ->orderByDesc('tip_total')
            ->get()
            ->map(function ($row) {
                $tip = round((float) $row->tip_total, 2);
                $sc = round((float) $row->service_charge_total, 2);

                return [
                    'waitstaff_id' => $row->waitstaff_id,
                    'waitstaff_name' => $row->waitstaff_name ?? 'Unassigned',
                    'tip_total' => $tip,
                    'service_charge_total' => $sc,
                    'combined_total' => round($tip + $sc, 2),
                    'count' => (int) $row->count,
                ];
            })
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_tips' => $totalTips,
                'total_service_charge' => $totalServiceCharge,
                'combined_total' => round($totalTips + $totalServiceCharge, 2),
                'transaction_count' => (int) ($totals->transaction_count ?? 0),
                'by_waitstaff' => $pooling,
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // BE #27: Multi-Zone Table Reservations
    // -------------------------------------------------------------------------

    public function listReservations(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ]);
        $query = DB::table('pos_table_reservations')->where('tenant_id', $tid);

        if ($request->filled('outlet_id')) {
            $query->where('outlet_id', (int) $request->query('outlet_id'));
        }
        if ($request->filled('zone')) {
            $query->where('zone', (string) $request->query('zone'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        if ($request->filled('date')) {
            $d = Carbon::parse((string) $request->query('date'));
            $query->whereBetween('reserved_for', [$d->copy()->startOfDay(), $d->copy()->endOfDay()]);
        } else {
            if ($request->filled('from')) {
                $query->where('reserved_for', '>=', Carbon::parse((string) $request->query('from'))->startOfDay());
            }
            if ($request->filled('to')) {
                $query->where('reserved_for', '<=', Carbon::parse((string) $request->query('to'))->endOfDay());
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderBy('reserved_for')->limit(200)->get(),
        ]);
    }

    public function storeReservation(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'outlet_id' => ['nullable', 'integer'],
            'table_id' => ['nullable', 'integer'],
            'table_name' => ['nullable', 'string', 'max:80'],
            'zone' => ['nullable', 'string', 'max:80'],
            'guest_name' => ['required', 'string', 'max:160'],
            'guest_phone' => ['nullable', 'string', 'max:50'],
            'party_size' => ['required', 'integer', 'min:1', 'max:200'],
            'reserved_for' => ['required', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:720'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'deposit_status' => ['nullable', 'in:none,pending,paid,refunded,forfeited'],
            'is_vip' => ['nullable', 'boolean'],
            'vip_tag' => ['nullable', 'string', 'max:60'],
            'status' => ['nullable', 'in:pending,confirmed'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if (! empty($v['outlet_id'])) {
            $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        }

        $tableName = $v['table_name'] ?? null;
        $zone = $v['zone'] ?? 'Main Floor';
        if (! empty($v['table_id'])) {
            $this->assertOwned('restaurant_tables', (int) $v['table_id'], $tid, 'Table');
            $tbl = DB::table('restaurant_tables')->where('id', (int) $v['table_id'])->where('tenant_id', $tid)->first();
            $tableName = $tableName ?: ($tbl->name ?? null);
            $zone = $v['zone'] ?? ($tbl->zone ?? $zone);
        }

        $depositAmount = round((float) ($v['deposit_amount'] ?? 0), 2);
        $depositStatus = $v['deposit_status'] ?? ($depositAmount > 0 ? 'pending' : 'none');

        $now = now();
        $id = DB::table('pos_table_reservations')->insertGetId([
            'tenant_id' => $tid,
            'outlet_id' => $v['outlet_id'] ?? null,
            'table_id' => $v['table_id'] ?? null,
            'table_name' => $tableName,
            'zone' => trim($zone),
            'guest_name' => trim($v['guest_name']),
            'guest_phone' => isset($v['guest_phone']) ? trim($v['guest_phone']) : null,
            'party_size' => (int) $v['party_size'],
            'reserved_for' => Carbon::parse($v['reserved_for'])->toDateTimeString(),
            'duration_minutes' => (int) ($v['duration_minutes'] ?? 90),
            'deposit_amount' => $depositAmount,
            'deposit_status' => $depositStatus,
            'is_vip' => (bool) ($v['is_vip'] ?? false),
            'vip_tag' => isset($v['vip_tag']) ? trim($v['vip_tag']) : null,
            'status' => $v['status'] ?? 'confirmed',
            'notes' => isset($v['notes']) ? trim($v['notes']) : null,
            'created_by' => $request->user()?->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('pos_table_reservations')->where('id', $id)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    public function updateReservation(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);

        return DB::transaction(function () use ($request, $id, $tid) {
            $existing = DB::table('pos_table_reservations')->where('id', $id)->where('tenant_id', $tid)->lockForUpdate()->first();
            if (! $existing) {
                return response()->json(['status' => 'error', 'message' => 'Reservation not found.'], 404);
            }

            $v = $request->validate([
                'table_id' => ['nullable', 'integer'],
                'table_name' => ['nullable', 'string', 'max:80'],
                'zone' => ['nullable', 'string', 'max:80'],
                'guest_name' => ['nullable', 'string', 'max:160'],
                'guest_phone' => ['nullable', 'string', 'max:50'],
                'party_size' => ['nullable', 'integer', 'min:1', 'max:200'],
                'reserved_for' => ['nullable', 'date'],
                'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:720'],
                'deposit_amount' => ['nullable', 'numeric', 'min:0'],
                'deposit_status' => ['nullable', 'in:none,pending,paid,refunded,forfeited'],
                'is_vip' => ['nullable', 'boolean'],
                'vip_tag' => ['nullable', 'string', 'max:60'],
                'status' => ['sometimes', 'required', 'in:pending,confirmed,seated,completed,cancelled,no_show'],
                'notes' => ['nullable', 'string', 'max:500'],
            ]);

            if (isset($v['status']) && $v['status'] !== $existing->status) {
                $allowed = self::RESERVATION_TRANSITIONS[$existing->status] ?? [];
                if (! in_array($v['status'], $allowed, true)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Cannot transition reservation from '{$existing->status}' to '{$v['status']}'.",
                    ], 422);
                }
            }

            if (! empty($v['table_id'])) {
                $this->assertOwned('restaurant_tables', (int) $v['table_id'], $tid, 'Table');
            }

            $updates = ['updated_at' => now()];
            foreach (['table_id', 'table_name', 'zone', 'guest_name', 'guest_phone', 'party_size', 'duration_minutes', 'deposit_status', 'vip_tag', 'status', 'notes'] as $field) {
                if (array_key_exists($field, $v)) {
                    $updates[$field] = is_string($v[$field]) ? trim($v[$field]) : $v[$field];
                }
            }
            if (array_key_exists('reserved_for', $v) && $v['reserved_for'] !== null) {
                $updates['reserved_for'] = Carbon::parse($v['reserved_for'])->toDateTimeString();
            }
            if (array_key_exists('deposit_amount', $v) && $v['deposit_amount'] !== null) {
                $updates['deposit_amount'] = round((float) $v['deposit_amount'], 2);
            }
            if (array_key_exists('is_vip', $v)) {
                $updates['is_vip'] = (bool) $v['is_vip'];
            }

            DB::table('pos_table_reservations')->where('id', $id)->where('tenant_id', $tid)->update($updates);

            return response()->json([
                'status' => 'success',
                'data' => DB::table('pos_table_reservations')->where('id', $id)->where('tenant_id', $tid)->first(),
            ]);
        });
    }

    // -------------------------------------------------------------------------
    // BE #28: KDS Station Routing Rules
    // -------------------------------------------------------------------------

    public function listKdsRoutes(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $query = DB::table('pos_kds_station_routes')->where('tenant_id', $tid);

        if ($request->filled('outlet_id')) {
            $query->where('outlet_id', (int) $request->query('outlet_id'));
        }
        if ($request->filled('station_name')) {
            $query->where('station_name', (string) $request->query('station_name'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderBy('priority')->orderBy('station_name')->get(),
        ]);
    }

    public function upsertKdsRoute(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'outlet_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'station_name' => ['required', 'string', 'max:60'],
            'printer_ip' => ['nullable', 'ip'],
            'printer_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (empty($v['category_id']) && empty($v['product_id'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Either category_id or product_id is required for a KDS station route.',
            ], 422);
        }

        if (! empty($v['outlet_id'])) {
            $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        }
        if (! empty($v['category_id'])) {
            $this->assertOwned('categories', (int) $v['category_id'], $tid, 'Category');
        }
        if (! empty($v['product_id'])) {
            $this->assertOwned('products', (int) $v['product_id'], $tid, 'Product');
        }

        $matchQuery = DB::table('pos_kds_station_routes')->where('tenant_id', $tid);
        if (isset($v['outlet_id'])) {
            $matchQuery->where('outlet_id', (int) $v['outlet_id']);
        } else {
            $matchQuery->whereNull('outlet_id');
        }
        if (isset($v['category_id'])) {
            $matchQuery->where('category_id', (int) $v['category_id']);
        } else {
            $matchQuery->whereNull('category_id');
        }
        if (isset($v['product_id'])) {
            $matchQuery->where('product_id', (int) $v['product_id']);
        } else {
            $matchQuery->whereNull('product_id');
        }

        $payload = [
            'station_name' => strtolower(trim($v['station_name'])),
            'printer_ip' => $v['printer_ip'] ?? null,
            'printer_port' => $v['printer_port'] ?? 9100,
            'priority' => (int) ($v['priority'] ?? 10),
            'is_active' => (bool) ($v['is_active'] ?? true),
            'updated_at' => now(),
        ];

        $existing = $matchQuery->first();
        if ($existing) {
            DB::table('pos_kds_station_routes')->where('id', $existing->id)->where('tenant_id', $tid)->update($payload);
            $id = $existing->id;
            $status = 200;
        } else {
            try {
                $id = DB::table('pos_kds_station_routes')->insertGetId(array_merge($payload, [
                    'tenant_id' => $tid,
                    'outlet_id' => $v['outlet_id'] ?? null,
                    'category_id' => $v['category_id'] ?? null,
                    'product_id' => $v['product_id'] ?? null,
                    'created_at' => now(),
                ]));

            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['station_name' => 'A matching record already exists.']);
            }
            $status = 201;
        }

        return response()->json([
            'status' => 'success',
            'data' => DB::table('pos_kds_station_routes')->where('id', $id)->where('tenant_id', $tid)->first(),
        ], $status);
    }

    // -------------------------------------------------------------------------
    // BE #29: Time-Based Promotions (Happy Hour / Scheduled Rules)
    // -------------------------------------------------------------------------

    public static function evaluatePromotionActive(object $promo, ?Carbon $now = null): bool
    {
        if (! $promo->is_active) {
            return false;
        }
        $now = $now ?? Carbon::now();

        if (! empty($promo->starts_at) && $now->toDateString() < substr((string) $promo->starts_at, 0, 10)) {
            return false;
        }
        if (! empty($promo->ends_at) && $now->toDateString() > substr((string) $promo->ends_at, 0, 10)) {
            return false;
        }

        if (! empty($promo->days_of_week)) {
            $days = is_string($promo->days_of_week) ? json_decode($promo->days_of_week, true) : $promo->days_of_week;
            if (is_array($days) && count($days) > 0) {
                $shortDay = strtolower($now->format('D'));
                $fullDay = strtolower($now->format('l'));
                $isoDay = (int) $now->dayOfWeekIso; // 1=Mon..7=Sun
                $normalized = array_map(fn ($d) => is_numeric($d) ? (int) $d : strtolower(trim((string) $d)), $days);
                $matched = in_array($shortDay, $normalized, true)
                    || in_array($fullDay, $normalized, true)
                    || in_array($isoDay, $normalized, true);
                if (! $matched) {
                    return false;
                }
            }
        }

        $startTime = $promo->start_time ? substr((string) $promo->start_time, 0, 5) : null;
        $endTime = $promo->end_time ? substr((string) $promo->end_time, 0, 5) : null;
        if ($startTime && $endTime) {
            $current = $now->format('H:i');
            if ($startTime <= $endTime) {
                if ($current < $startTime || $current > $endTime) {
                    return false;
                }
            } else {
                // Overnight window (e.g. 22:00 - 02:00)
                if ($current < $startTime && $current > $endTime) {
                    return false;
                }
            }
        }

        return true;
    }

    public function listPromotions(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $now = Carbon::now();
        $rows = DB::table('pos_promotions')
            ->where('tenant_id', $tid)
            ->orderByDesc('priority')
            ->orderBy('name')
            ->get()
            ->map(function ($row) use ($now) {
                $row->days_of_week = is_string($row->days_of_week) ? json_decode($row->days_of_week, true) : $row->days_of_week;
                $row->is_currently_active = self::evaluatePromotionActive($row, $now);

                return $row;
            });

        return response()->json([
            'status' => 'success',
            'evaluated_at' => $now->toIso8601String(),
            'data' => $rows,
        ]);
    }

    public function storePromotion(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:400'],
            'promo_type' => ['nullable', 'in:percentage,fixed,bogo,bundle'],
            'discount_value' => ['required', 'numeric', 'min:0'],
            'min_spend' => ['nullable', 'numeric', 'min:0'],
            'max_discount' => ['nullable', 'numeric', 'min:0'],
            'days_of_week' => ['nullable', 'array', 'list', 'max:7'],
            'days_of_week.*' => ['required', 'distinct', 'regex:/^([1-7]|mon(day)?|tue(sday)?|wed(nesday)?|thu(rsday)?|fri(day)?|sat(urday)?|sun(day)?)$/iD'],
            'start_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'end_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', ...($request->filled('starts_at') ? ['after_or_equal:starts_at'] : [])],
            'category_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'outlet_id' => ['nullable', 'integer'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (($v['promo_type'] ?? 'percentage') === 'percentage' && (float) $v['discount_value'] > 100) {
            return response()->json(['status' => 'error', 'message' => 'Percentage discount cannot exceed 100%.'], 422);
        }

        if (! empty($v['category_id'])) {
            $this->assertOwned('categories', (int) $v['category_id'], $tid, 'Category');
        }
        if (! empty($v['product_id'])) {
            $this->assertOwned('products', (int) $v['product_id'], $tid, 'Product');
        }
        if (! empty($v['outlet_id'])) {
            $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        }

        $now = now();
        $id = DB::table('pos_promotions')->insertGetId([
            'tenant_id' => $tid,
            'name' => trim($v['name']),
            'description' => isset($v['description']) ? trim($v['description']) : null,
            'promo_type' => $v['promo_type'] ?? 'percentage',
            'discount_value' => round((float) $v['discount_value'], 2),
            'min_spend' => round((float) ($v['min_spend'] ?? 0), 2),
            'max_discount' => isset($v['max_discount']) ? round((float) $v['max_discount'], 2) : null,
            'days_of_week' => isset($v['days_of_week']) ? json_encode(array_values($v['days_of_week'])) : null,
            'start_time' => isset($v['start_time']) ? substr($v['start_time'], 0, 5) : null,
            'end_time' => isset($v['end_time']) ? substr($v['end_time'], 0, 5) : null,
            'starts_at' => $v['starts_at'] ?? null,
            'ends_at' => $v['ends_at'] ?? null,
            'category_id' => $v['category_id'] ?? null,
            'product_id' => $v['product_id'] ?? null,
            'outlet_id' => $v['outlet_id'] ?? null,
            'priority' => (int) ($v['priority'] ?? 10),
            'is_active' => (bool) ($v['is_active'] ?? true),
            'created_by' => $request->user()?->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $row = DB::table('pos_promotions')->where('id', $id)->where('tenant_id', $tid)->first();
        $row->days_of_week = is_string($row->days_of_week) ? json_decode($row->days_of_week, true) : $row->days_of_week;
        $row->is_currently_active = self::evaluatePromotionActive($row, Carbon::now());

        return response()->json(['status' => 'success', 'data' => $row], 201);
    }

    public function updatePromotion(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $existing = DB::table('pos_promotions')->where('id', $id)->where('tenant_id', $tid)->first();
        if (! $existing) {
            return response()->json(['status' => 'error', 'message' => 'Promotion not found.'], 404);
        }

        $v = $request->validate([
            'name' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:400'],
            'promo_type' => ['nullable', 'in:percentage,fixed,bogo,bundle'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'min_spend' => ['nullable', 'numeric', 'min:0'],
            'max_discount' => ['nullable', 'numeric', 'min:0'],
            'days_of_week' => ['nullable', 'array', 'list', 'max:7'],
            'days_of_week.*' => ['required', 'distinct', 'regex:/^([1-7]|mon(day)?|tue(sday)?|wed(nesday)?|thu(rsday)?|fri(day)?|sat(urday)?|sun(day)?)$/iD'],
            'start_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'end_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', ...($request->filled('starts_at') ? ['after_or_equal:starts_at'] : [])],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $dates = array_replace((array) $existing, $v);
        abort_if($dates['starts_at'] && $dates['ends_at'] && Carbon::parse($dates['starts_at'])->gt(Carbon::parse($dates['ends_at'])), 422, 'Invalid promotion dates.');
        $effectiveType = $v['promo_type'] ?? $existing->promo_type;
        $effectiveVal = isset($v['discount_value']) ? (float) $v['discount_value'] : (float) $existing->discount_value;
        if ($effectiveType === 'percentage' && $effectiveVal > 100) {
            return response()->json(['status' => 'error', 'message' => 'Percentage discount cannot exceed 100%.'], 422);
        }

        $updates = ['updated_at' => now()];
        foreach (['name', 'description', 'promo_type', 'starts_at', 'ends_at', 'priority'] as $f) {
            if (array_key_exists($f, $v)) {
                $updates[$f] = is_string($v[$f]) ? trim($v[$f]) : $v[$f];
            }
        }
        foreach (['discount_value', 'min_spend', 'max_discount'] as $f) {
            if (array_key_exists($f, $v)) {
                $updates[$f] = $v[$f] !== null ? round((float) $v[$f], 2) : null;
            }
        }
        if (array_key_exists('days_of_week', $v)) {
            $updates['days_of_week'] = $v['days_of_week'] !== null ? json_encode(array_values($v['days_of_week'])) : null;
        }
        if (array_key_exists('start_time', $v)) {
            $updates['start_time'] = $v['start_time'] ? substr($v['start_time'], 0, 5) : null;
        }
        if (array_key_exists('end_time', $v)) {
            $updates['end_time'] = $v['end_time'] ? substr($v['end_time'], 0, 5) : null;
        }
        if (array_key_exists('is_active', $v)) {
            $updates['is_active'] = (bool) $v['is_active'];
        }

        DB::table('pos_promotions')->where('id', $id)->where('tenant_id', $tid)->update($updates);

        $row = DB::table('pos_promotions')->where('id', $id)->where('tenant_id', $tid)->first();
        $row->days_of_week = is_string($row->days_of_week) ? json_decode($row->days_of_week, true) : $row->days_of_week;
        $row->is_currently_active = self::evaluatePromotionActive($row, Carbon::now());

        return response()->json(['status' => 'success', 'data' => $row]);
    }
}
