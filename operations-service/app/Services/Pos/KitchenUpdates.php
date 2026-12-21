<?php

namespace App\Services\Pos;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class KitchenUpdates
{
    public static function notify(int $tenant, ?int $outlet): void
    {
        DB::afterCommit(function () use ($tenant, $outlet) {
            $key = "kds_last_update_time_tenant_{$tenant}";
            $tick = microtime(true);
            Cache::put($key, $tick, 86400);
            if ($outlet) {
                Cache::put($key."_outlet_{$outlet}", $tick, 86400);
            }
        });
    }
}
