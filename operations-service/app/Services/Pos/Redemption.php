<?php

namespace App\Services\Pos;

use Closure;
use Illuminate\Support\Facades\DB;

final class Redemption
{
    public static function apply(int $tenant, int $actor, string $kind, array $data, Closure $redeem): array
    {
        $key = ['tenant_id' => $tenant, 'kind' => $kind, 'idempotency_key' => $data['idempotency_key']];
        ksort($data);
        $hash = hash_hmac('sha256', json_encode([$actor, $data], JSON_THROW_ON_ERROR), config('app.key'));

        return DB::transaction(function () use ($key, $hash, $redeem, $data, $tenant) {
            $inserted = DB::table('pos_redemptions')->insertOrIgnore($key + ['request_hash' => $hash, 'created_at' => now()]);
            $record = DB::table('pos_redemptions')->where($key)->lockForUpdate()->first();
            abort_unless($record && hash_equals($record->request_hash, $hash), 409, 'Redemption key already used with different input.');
            if (! $inserted) {
                return json_decode($record->result, true, flags: JSON_THROW_ON_ERROR);
            }
            if (isset($data['sale_id'])) {
                $sale = DB::table('sales')->where('tenant_id', $tenant)->where('id', $data['sale_id'])->lockForUpdate()->first();
                abort_unless($sale && ! in_array($sale->status, ['voided', 'refunded', 'partially_refunded', 'split_parent'], true),
                    422, 'Cannot redeem against this sale.');
            }
            $result = $redeem();
            if (isset($result['error'])) {
                DB::table('pos_redemptions')->where($key)->delete();
            } else {
                DB::table('pos_redemptions')->where($key)->update(['result' => json_encode($result, JSON_THROW_ON_ERROR)]);
            }

            return $result;
        }, 3);
    }
}
