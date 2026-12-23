<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-19
 * Task: POS-Enterprise-Suite (BE #30–#33) - Gift Cards, Hardware Printers, Supervisor Overrides & Void, Loyalty
 */

namespace App\Http\Controllers\Api\V1\Pos;

use App\Http\Controllers\Controller;
use App\Services\OperationApproval;
use App\Services\Pos\Redemption;
use App\Services\Pos\Registers;
use App\Services\Pos\SaleVoid;
use App\Services\TenantAuthorizationService;
use App\Traits\ResolvesTenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PosStoredValueAndHardwareController extends Controller
{
    use ResolvesTenantContext;

    private const GIFT_CARD_PUBLIC_COLUMNS = [
        'id', 'tenant_id', 'code', 'type', 'initial_balance', 'current_balance',
        'currency', 'customer_id', 'status', 'expires_at', 'issued_by', 'notes',
        'created_at', 'updated_at',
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

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function generateCardCode(int $tid): string
    {
        for ($i = 0; $i < 10; $i++) {
            $code = str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT)
                .str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
            $exists = DB::table('pos_gift_cards')->where('tenant_id', $tid)->where('code', $code)->exists();
            if (! $exists) {
                return $code;
            }
        }

        abort(500, 'Could not generate a unique gift card code.');
    }

    public function listGiftCards(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $query = DB::table('pos_gift_cards')
            ->where('tenant_id', $tid)
            ->select(self::GIFT_CARD_PUBLIC_COLUMNS);

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        if ($request->filled('type')) {
            $query->where('type', (string) $request->query('type'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('created_at')->limit(200)->get(),
        ]);
    }

    public function issueGiftCard(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'code' => ['nullable', 'string', 'max:64'],
            'pin' => ['required', 'regex:/^\d{4,8}$/'],
            'type' => ['nullable', 'in:gift_card,store_credit'],
            'initial_balance' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'currency' => ['nullable', 'string', 'max:10'],
            'customer_id' => ['nullable', 'integer'],
            'expires_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        if (! empty($v['customer_id'])) {
            $this->assertOwned('customers', (int) $v['customer_id'], $tid, 'Customer');
        }

        $code = isset($v['code']) && trim($v['code']) !== ''
            ? strtoupper(trim($v['code']))
            : $this->generateCardCode($tid);

        if (DB::table('pos_gift_cards')->where('tenant_id', $tid)->where('code', $code)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'A gift card with this code already exists.'], 422);
        }

        $amount = round((float) $v['initial_balance'], 2);
        $pinHash = Hash::make($v['pin']);
        $userId = $request->user()?->id;

        try {
            $cardId = DB::transaction(function () use ($tid, $code, $pinHash, $v, $amount, $userId) {
                $now = now();
                $id = DB::table('pos_gift_cards')->insertGetId([
                    'tenant_id' => $tid,
                    'code' => $code,
                    'pin_hash' => $pinHash,
                    'type' => $v['type'] ?? 'gift_card',
                    'initial_balance' => $amount,
                    'current_balance' => $amount,
                    'currency' => strtoupper(trim((string) ($v['currency'] ?? 'USD'))),
                    'customer_id' => $v['customer_id'] ?? null,
                    'status' => 'active',
                    'expires_at' => $v['expires_at'] ?? null,
                    'issued_by' => $userId,
                    'notes' => isset($v['notes']) ? trim($v['notes']) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('pos_gift_card_transactions')->insert([
                    'tenant_id' => $tid,
                    'gift_card_id' => $id,
                    'type' => 'issue',
                    'amount' => $amount,
                    'balance_before' => 0.00,
                    'balance_after' => $amount,
                    'reference' => 'ISSUE-'.$code,
                    'notes' => $v['notes'] ?? 'Initial card issuance',
                    'performed_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return $id;
            });

        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'A matching record already exists.']);
        }
        $card = DB::table('pos_gift_cards')
            ->where('id', $cardId)
            ->where('tenant_id', $tid)
            ->select(self::GIFT_CARD_PUBLIC_COLUMNS)
            ->first();

        return response()->json(['status' => 'success', 'data' => $card], 201);
    }

    public function lookupGiftCard(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $code = strtoupper(trim((string) $request->query('code', '')));
        if ($code === '') {
            return response()->json(['status' => 'error', 'message' => 'Query parameter code is required.'], 422);
        }

        $card = DB::table('pos_gift_cards')
            ->where('tenant_id', $tid)
            ->where('code', $code)
            ->select(self::GIFT_CARD_PUBLIC_COLUMNS)
            ->first();

        if (! $card) {
            return response()->json(['status' => 'error', 'message' => 'Gift card not found.'], 404);
        }

        $transactions = DB::table('pos_gift_card_transactions')
            ->where('tenant_id', $tid)
            ->where('gift_card_id', $card->id)
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'card' => $card,
                'transactions' => $transactions,
            ],
        ]);
    }

    public function redeemStoreCredit(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:64'],
            'pin' => ['required', 'string', 'max:16'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'sale_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        if (! empty($v['sale_id'])) {
            $this->assertOwned('sales', (int) $v['sale_id'], $tid, 'Sale');
        }

        $code = strtoupper(trim($v['code']));
        $redeemAmount = round((float) $v['amount'], 2);
        $userId = $request->user()?->id;

        $result = Redemption::apply($tid, $userId, 'gift_card', $v, function () use ($tid, $code, $v, $redeemAmount, $userId) {
            $card = DB::table('pos_gift_cards')
                ->where('tenant_id', $tid)
                ->where('code', $code)
                ->lockForUpdate()
                ->first();

            if (! $card) {
                return ['error' => 'Gift card not found.', 'status' => 404];
            }

            if ($card->status !== 'active') {
                return ['error' => "Gift card is {$card->status} and cannot be redeemed.", 'status' => 422];
            }

            if (! empty($card->expires_at) && substr((string) $card->expires_at, 0, 10) < now()->toDateString()) {
                return ['error' => 'Gift card has expired.', 'status' => 422];
            }

            if (! Hash::check($v['pin'], (string) $card->pin_hash)) {
                return ['error' => 'Invalid gift card PIN.', 'status' => 403];
            }

            $balanceBefore = round((float) $card->current_balance, 2);
            if ($redeemAmount > $balanceBefore) {
                return ['error' => 'Insufficient gift card balance.', 'status' => 422];
            }

            $balanceAfter = round($balanceBefore - $redeemAmount, 2);
            $newStatus = $balanceAfter <= 0 ? 'depleted' : 'active';
            $now = now();

            DB::table('pos_gift_cards')
                ->where('id', $card->id)
                ->where('tenant_id', $tid)
                ->update([
                    'current_balance' => $balanceAfter,
                    'status' => $newStatus,
                    'updated_at' => $now,
                ]);

            $txId = DB::table('pos_gift_card_transactions')->insertGetId([
                'tenant_id' => $tid,
                'gift_card_id' => $card->id,
                'type' => 'redeem',
                'amount' => $redeemAmount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'sale_id' => $v['sale_id'] ?? null,
                'reference' => $v['reference'] ?? null,
                'notes' => $v['notes'] ?? 'POS redemption',
                'performed_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $publicCard = DB::table('pos_gift_cards')
                ->where('id', $card->id)
                ->where('tenant_id', $tid)
                ->select(self::GIFT_CARD_PUBLIC_COLUMNS)
                ->first();

            return [
                'status' => 200,
                'data' => [
                    'card' => $publicCard,
                    'transaction_id' => $txId,
                    'redeemed_amount' => $redeemAmount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                ],
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['status' => 'error', 'message' => $result['error']], $result['status']);
        }

        return response()->json(['status' => 'success', 'data' => $result['data']]);
    }

    // -------------------------------------------------------------------------
    // BE #31: Hardware Printers & Print Job Spooler
    // -------------------------------------------------------------------------

    public function listPrinters(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $query = DB::table('pos_printers')->where('tenant_id', $tid);

        if ($request->filled('outlet_id')) {
            $query->where('outlet_id', (int) $request->query('outlet_id'));
        }
        if ($request->filled('role')) {
            $query->where('role', (string) $request->query('role'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderBy('name')->get(),
        ]);
    }

    public function storePrinter(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'outlet_id' => ['nullable', 'integer'],
            'register_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:120'],
            'role' => ['nullable', 'in:receipt,kitchen,bar,label,drawer,scale'],
            'connection_type' => ['nullable', 'in:network,usb,bluetooth,serial'],
            'ip_address' => ['nullable', 'ip'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'paper_width' => ['nullable', 'in:58mm,80mm,A4,label'],
            'station_name' => ['nullable', 'string', 'max:60'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $connType = $v['connection_type'] ?? 'network';
        if ($connType === 'network' && empty($v['ip_address'])) {
            return response()->json(['status' => 'error', 'message' => 'ip_address is required for network printers.'], 422);
        }

        if (! empty($v['outlet_id'])) {
            $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        }
        if (! empty($v['register_id'])) {
            $register = Registers::scoped($tid)->where('r.id', $v['register_id'])->first(['r.outlet_id']);
            abort_unless($register && (int) ($v['outlet_id'] ?? $register->outlet_id) === (int) $register->outlet_id, 422, 'Invalid register for this outlet.');
            $v['outlet_id'] = $register->outlet_id;
        }

        $id = DB::transaction(function () use ($tid, $v, $connType) {
            if ($v['is_default'] ?? false) {
                DB::table('pos_printers')->where('tenant_id', $tid)
                    ->where('outlet_id', $v['outlet_id'] ?? null)->where('register_id', $v['register_id'] ?? null)
                    ->where('role', $v['role'] ?? 'receipt')->where('is_default', true)
                    ->update(['is_default' => false, 'updated_at' => now()]);
            }
            $now = now();

            return DB::table('pos_printers')->insertGetId([
                'tenant_id' => $tid,
                'outlet_id' => $v['outlet_id'] ?? null,
                'register_id' => $v['register_id'] ?? null,
                'name' => trim($v['name']),
                'role' => $v['role'] ?? 'receipt',
                'connection_type' => $connType,
                'ip_address' => $v['ip_address'] ?? null,
                'port' => $v['port'] ?? 9100,
                'paper_width' => $v['paper_width'] ?? '80mm',
                'station_name' => isset($v['station_name']) ? strtolower(trim($v['station_name'])) : null,
                'is_default' => (bool) ($v['is_default'] ?? false),
                'is_active' => (bool) ($v['is_active'] ?? true),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        });

        return response()->json([
            'status' => 'success',
            'data' => DB::table('pos_printers')->where('id', $id)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    public function queuePrintJob(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'printer_id' => ['nullable', 'integer'],
            'outlet_id' => ['nullable', 'integer'],
            'job_type' => ['required', 'in:receipt,kitchen_ticket,drawer_kick,scale_read'],
            'reference_type' => ['nullable', 'string', 'max:40'],
            'reference_id' => ['nullable', 'string', 'max:80'],
            'payload' => ['nullable', 'array'],
            'copies' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        if (! empty($v['printer_id'])) {
            $this->assertOwned('pos_printers', (int) $v['printer_id'], $tid, 'Printer');
        }
        if (! empty($v['outlet_id'])) {
            $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        }

        $now = now();
        $id = DB::table('pos_print_jobs')->insertGetId([
            'tenant_id' => $tid,
            'printer_id' => $v['printer_id'] ?? null,
            'outlet_id' => $v['outlet_id'] ?? null,
            'job_type' => $v['job_type'],
            'reference_type' => $v['reference_type'] ?? null,
            'reference_id' => $v['reference_id'] ?? null,
            'payload' => isset($v['payload']) ? json_encode($v['payload']) : null,
            'copies' => (int) ($v['copies'] ?? 1),
            'status' => 'queued',
            'queued_by' => $request->user()?->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $job = DB::table('pos_print_jobs')->where('id', $id)->where('tenant_id', $tid)->first();
        $job->payload = is_string($job->payload) ? json_decode($job->payload, true) : $job->payload;

        return response()->json(['status' => 'success', 'data' => $job], 201);
    }

    // -------------------------------------------------------------------------
    // BE #32: Supervisor PIN Overrides & Transactional Sale Void
    // -------------------------------------------------------------------------

    public function supervisorOverride(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'pin' => ['required', 'regex:/^\d{4,8}$/'],
            'action' => ['required', 'string', 'max:60'],
            'reason' => ['required', 'string', 'max:400'],
            'outlet_id' => ['nullable', 'integer'],
            'target_type' => ['nullable', 'string', 'max:60'],
            'target_id' => ['nullable', 'string', 'max:80'],
            'metadata' => ['nullable', 'array'],
        ]);

        if (! empty($v['outlet_id'])) {
            $this->assertOwned('outlets', (int) $v['outlet_id'], $tid, 'Outlet');
        }

        $supervisor = TenantAuthorizationService::authorizedSupervisor($request, $v['pin'], $tid);
        $approved = $supervisor !== null;
        $now = now();

        $id = DB::table('pos_supervisor_overrides')->insertGetId([
            'tenant_id' => $tid,
            'outlet_id' => $v['outlet_id'] ?? null,
            'supervisor_user_id' => $supervisor?->id,
            'supervisor_name' => $supervisor?->name,
            'requested_by_user_id' => $request->user()?->id,
            'action' => strtolower(trim($v['action'])),
            'target_type' => $v['target_type'] ?? null,
            'target_id' => $v['target_id'] ?? null,
            'reason' => trim($v['reason']),
            'metadata' => isset($v['metadata']) ? json_encode($v['metadata']) : null,
            'approved' => $approved,
            'ip_address' => $request->ip(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (! $approved) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid supervisor PIN or no authorized supervisor PIN configured for this organization.',
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => DB::table('pos_supervisor_overrides')->where('id', $id)->where('tenant_id', $tid)->first(),
        ], 201);
    }

    public function voidSale(Request $request, int $id): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'pin' => ['required', 'regex:/^\d{4,8}$/'],
            'reason' => ['required', 'string', 'max:400'],
        ]);

        $supervisor = TenantAuthorizationService::authorizedSupervisor($request, $v['pin'], $tid);
        if (! $supervisor) {
            DB::table('pos_supervisor_overrides')->insert([
                'tenant_id' => $tid,
                'requested_by_user_id' => $request->user()?->id,
                'action' => 'void_sale',
                'target_type' => 'sale',
                'target_id' => (string) $id,
                'reason' => trim($v['reason']),
                'approved' => false,
                'ip_address' => $request->ip(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Invalid supervisor PIN or no authorized supervisor PIN configured for this organization.',
            ], 403);
        }

        $sale = DB::table('sales')->where('id', $id)->where('tenant_id', $tid)->first();
        if (! $sale || $sale->status !== 'completed') {
            return response()->json(['status' => 'error', 'message' => $sale ? 'Only completed sales can be voided.' : 'Sale not found.'], $sale ? 422 : 404);
        }

        return app(OperationApproval::class)->run($request, $tid, 'pos_voids', $sale->grand_total,
            ['void', $id, $v['reason'], $sale->currency],
            fn () => $this->commitVoid($request, $tid, $id, $v['reason'], $supervisor, $sale->grand_total), $supervisor);
    }

    private function commitVoid(Request $request, int $tid, int $id, string $reason, object $supervisor, string $amount): JsonResponse
    {
        $result = DB::transaction(function () use ($tid, $id, $reason, $request, $supervisor, $amount) {
            $sale = DB::table('sales')
                ->where('id', $id)
                ->where('tenant_id', $tid)
                ->lockForUpdate()
                ->first();

            if (! $sale) {
                return ['error' => 'Sale not found.', 'status' => 404];
            }

            if ($sale->status !== 'completed') {
                return ['error' => 'Only completed sales can be voided.', 'status' => 422];
            }

            abort_if((string) $sale->grand_total !== $amount, 409, 'Sale total changed. Review the sale again.');
            app(SaleVoid::class)->reverse($sale, $request->user(), $reason);
            $now = now();
            DB::table('sales')
                ->where('id', $id)
                ->where('tenant_id', $tid)
                ->update([
                    'status' => 'voided',
                    'updated_at' => $now,
                ]);

            $overrideId = DB::table('pos_supervisor_overrides')->insertGetId([
                'tenant_id' => $tid,
                'outlet_id' => $sale->outlet_id ?? null,
                'supervisor_user_id' => $supervisor->id,
                'supervisor_name' => $supervisor->name,
                'requested_by_user_id' => $request->user()?->id,
                'action' => 'void_sale',
                'target_type' => 'sale',
                'target_id' => (string) $id,
                'reason' => trim($reason),
                'metadata' => json_encode([
                    'receipt_number' => $sale->receipt_number ?? null,
                    'previous_status' => $sale->status,
                    'grand_total' => (float) ($sale->grand_total ?? 0),
                ]),
                'approved' => true,
                'ip_address' => $request->ip(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'status' => 200,
                'data' => [
                    'sale_id' => $id,
                    'receipt_number' => $sale->receipt_number ?? null,
                    'previous_status' => $sale->status,
                    'status' => 'voided',
                    'override_id' => $overrideId,
                    'approved_by' => $supervisor->name,
                ],
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['status' => 'error', 'message' => $result['error']], $result['status']);
        }

        return response()->json(['status' => 'success', 'data' => $result['data']]);
    }

    // -------------------------------------------------------------------------
    // BE #33: Customer Loyalty Profile & Redemption
    // -------------------------------------------------------------------------

    private function getLoyaltySettings(int $tid): object
    {
        $now = now();
        DB::table('pos_loyalty_settings')->insertOrIgnore([
            'tenant_id' => $tid,
            'points_per_dollar' => 1.0000,
            'dollar_per_point' => 0.0100,
            'silver_threshold' => 0,
            'gold_threshold' => 500,
            'platinum_threshold' => 2000,
            'min_redeem_points' => 10,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('pos_loyalty_settings')->where('tenant_id', $tid)->first();
    }

    private function computeTier(int $points, object $settings): string
    {
        if ($points >= (int) $settings->platinum_threshold) {
            return 'Platinum';
        }
        if ($points >= (int) $settings->gold_threshold) {
            return 'Gold';
        }

        return 'Silver';
    }

    public function getLoyaltyProfile(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json(['status' => 'error', 'message' => 'Query parameter q is required.'], 422);
        }

        $settings = $this->getLoyaltySettings($tid);
        $like = '%'.$this->escapeLike($q).'%';

        $customers = DB::table('customers')
            ->where('tenant_id', $tid)
            ->where(function ($sub) use ($like) {
                $sub->where('phone', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('code', 'like', $like);
            })
            ->orderBy('name')
            ->limit(25)
            ->get();

        $ids = $customers->pluck('id')->all();
        $txMap = empty($ids)
            ? collect()
            : DB::table('pos_loyalty_transactions')
                ->where('tenant_id', $tid)
                ->whereIn('customer_id', $ids)
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('customer_id');

        $profiles = $customers->map(function ($customer) use ($settings, $txMap) {
            $points = (int) ($customer->loyalty_points ?? 0);
            $recentTx = ($txMap[$customer->id] ?? collect())->take(10)->values();

            return [
                'customer_id' => $customer->id,
                'name' => $customer->name,
                'code' => $customer->code ?? null,
                'email' => $customer->email ?? null,
                'phone' => $customer->phone ?? null,
                'loyalty_points' => $points,
                'total_spent' => round((float) ($customer->total_spent ?? 0), 2),
                'tier' => $this->computeTier($points, $settings),
                'cash_value' => round($points * (float) $settings->dollar_per_point, 2),
                'recent_transactions' => $recentTx,
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'settings' => [
                'points_per_dollar' => (float) $settings->points_per_dollar,
                'dollar_per_point' => (float) $settings->dollar_per_point,
                'min_redeem_points' => (int) $settings->min_redeem_points,
                'gold_threshold' => (int) $settings->gold_threshold,
                'platinum_threshold' => (int) $settings->platinum_threshold,
            ],
            'data' => $profiles,
        ]);
    }

    public function redeemLoyaltyPoints(Request $request): JsonResponse
    {
        $tid = $this->tenantInt($request);
        $v = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:100'],
            'customer_id' => ['required', 'integer'],
            'points' => ['required', 'integer', 'min:1'],
            'sale_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        if (! empty($v['sale_id'])) {
            $this->assertOwned('sales', (int) $v['sale_id'], $tid, 'Sale');
        }

        $settings = $this->getLoyaltySettings($tid);
        abort_unless($settings->is_active, 422, 'Loyalty redemption is disabled.');
        $pointsToRedeem = (int) $v['points'];
        if ($pointsToRedeem < (int) $settings->min_redeem_points) {
            return response()->json([
                'status' => 'error',
                'message' => "Minimum redemption is {$settings->min_redeem_points} points.",
            ], 422);
        }

        $userId = $request->user()?->id;

        $result = Redemption::apply($tid, $userId, 'loyalty', $v, function () use ($tid, $v, $pointsToRedeem, $settings, $userId) {
            $customer = DB::table('customers')
                ->where('id', (int) $v['customer_id'])
                ->where('tenant_id', $tid)
                ->lockForUpdate()
                ->first();

            if (! $customer) {
                return ['error' => 'Customer not found.', 'status' => 404];
            }

            if (! $customer->is_active) {
                return ['error' => 'Customer is inactive.', 'status' => 422];
            }
            $currentPoints = (int) ($customer->loyalty_points ?? 0);
            if ($pointsToRedeem > $currentPoints) {
                return ['error' => 'Insufficient loyalty points.', 'status' => 422];
            }

            $balanceAfter = $currentPoints - $pointsToRedeem;
            $cashValue = round($pointsToRedeem * (float) $settings->dollar_per_point, 2);
            $now = now();

            DB::table('customers')
                ->where('id', $customer->id)
                ->where('tenant_id', $tid)
                ->update([
                    'loyalty_points' => $balanceAfter,
                    'updated_at' => $now,
                ]);

            $txId = DB::table('pos_loyalty_transactions')->insertGetId([
                'tenant_id' => $tid,
                'customer_id' => $customer->id,
                'sale_id' => $v['sale_id'] ?? null,
                'type' => 'redeem',
                'points' => -$pointsToRedeem,
                'balance_after' => $balanceAfter,
                'cash_value' => $cashValue,
                'notes' => $v['notes'] ?? 'POS loyalty redemption',
                'performed_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'status' => 200,
                'data' => [
                    'transaction_id' => $txId,
                    'customer_id' => $customer->id,
                    'points_redeemed' => $pointsToRedeem,
                    'balance_after' => $balanceAfter,
                    'cash_value' => $cashValue,
                    'tier' => $this->computeTier($balanceAfter, $settings),
                ],
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['status' => 'error', 'message' => $result['error']], $result['status']);
        }

        return response()->json(['status' => 'success', 'data' => $result['data']]);
    }
}
