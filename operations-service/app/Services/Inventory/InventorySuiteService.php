<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phases-1-5 - Shared Inventory Suite Service Helpers
 */

namespace App\Services\Inventory;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class InventorySuiteService
{
    public static function assertPeriodOpen(int $tenantId, ?string $date = null): void
    {
        $d = $date ? Carbon::parse($date) : now();
        $now = now();
        DB::table('inventory_periods')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'year' => $d->year,
            'month' => $d->month,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $row = DB::table('inventory_periods')
            ->where('tenant_id', $tenantId)
            ->where('year', $d->year)
            ->where('month', $d->month)
            ->lockForUpdate()
            ->first(['status']);

        if ($row && $row->status === 'closed') {
            throw ValidationException::withMessages([
                'period' => "Inventory period {$d->format('Y-m')} is closed and locked.",
            ]);
        }
    }

    public static function assertOwned(string $table, int $id, int $tenantId, string $label = 'Record'): void
    {
        if (! Schema::hasTable($table)) {
            abort(422, "{$label} table not available.");
        }
        abort_unless(Schema::hasColumn($table, 'tenant_id'), 422, "{$label} is not tenant-scoped.");
        $exists = DB::table($table)->where('id', $id)->where('tenant_id', $tenantId)->exists();
        abort_unless($exists, 422, "{$label} does not belong to this organization.");
    }

    public static function recordMasterAudit(
        int $tenantId,
        string $entityType,
        string $entityId,
        string $action,
        array $changes = [],
        ?Request $request = null
    ): void {
        if (! Schema::hasTable('inventory_master_audit_logs')) {
            return;
        }
        $user = $request?->user();
        DB::table('inventory_master_audit_logs')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'ip_address' => $request?->ip(),
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => $action,
            'changes' => empty($changes) ? null : json_encode($changes),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function dispatchWebhookEvent(int $tenantId, string $event, array $payload): int
    {
        if (! Schema::hasTable('inventory_webhooks')) {
            return 0;
        }
        $hooks = DB::table('inventory_webhooks')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        $queued = 0;
        $now = now();
        $json = json_encode(['event' => $event, 'tenant_id' => $tenantId, 'timestamp' => $now->toIso8601String(), 'data' => $payload]) ?: '{}';

        foreach ($hooks as $h) {
            $events = json_decode((string) $h->events, true) ?: [];
            if (! in_array($event, $events, true) && ! in_array('*', $events, true)) {
                continue;
            }
            $rawSecret = (string) $h->signing_secret;
            try {
                $rawSecret = Crypt::decryptString($rawSecret);
            } catch (\Throwable) {
                // Legacy plaintext fallback for existing test rows
            }
            $sig = hash_hmac('sha256', $json, $rawSecret);
            DB::table('inventory_webhook_deliveries')->insert([
                'tenant_id' => $tenantId,
                'webhook_id' => $h->id,
                'event' => $event,
                'payload' => $json,
                'signature' => $sig,
                'status' => 'queued',
                'attempts' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $queued++;
        }

        return $queued;
    }

    public static function ean13CheckDigit(string $digits12): int
    {
        $clean = preg_replace('/\D/', '', $digits12) ?? '';
        $padded = str_pad(substr($clean, 0, 12), 12, '0', STR_PAD_LEFT);
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += ((int) $padded[$i]) * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - ($sum % 10)) % 10;
    }

    public static function generateEan13(int $tenantId, int $productId): string
    {
        $base = '884'.str_pad((string) ($tenantId % 1000), 3, '0', STR_PAD_LEFT).str_pad((string) ($productId % 1000000), 6, '0', STR_PAD_LEFT);

        return $base.self::ean13CheckDigit($base);
    }

    public static function escapeLike(string $q): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($q));
    }
}
