<?php

namespace App\Services\Pos;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Registers
{
    public static function scoped(int $tenant): Builder
    {
        return DB::table('registers as r')->join('outlets as o', 'r.outlet_id', '=', 'o.id')
            ->where('o.tenant_id', $tenant)
            ->when(Schema::hasColumn('registers', 'tenant_id'), fn ($query) => $query->where(fn ($row) => $row->whereNull('r.tenant_id')->orWhere('r.tenant_id', $tenant)));
    }
}
