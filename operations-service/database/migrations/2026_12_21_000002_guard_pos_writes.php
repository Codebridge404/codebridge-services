<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL DDL commits implicitly. Detect legacy collisions before adding any columns.
        $registerConflict = DB::table('registers')->selectRaw('1')->whereNotNull('outlet_id')->whereNotNull('code')
            ->groupByRaw('outlet_id, UPPER(TRIM(code))')->havingRaw('COUNT(*) > 1')->exists();
        $routeConflict = DB::table('pos_kds_station_routes')->selectRaw('1')
            ->groupByRaw('tenant_id, COALESCE(outlet_id, 0), COALESCE(category_id, 0), COALESCE(product_id, 0)')
            ->havingRaw('COUNT(*) > 1')->exists();
        if ($registerConflict || $routeConflict) {
            throw new RuntimeException('Resolve duplicate register codes or KDS routes before migrating. No records were changed.');
        }

        Schema::table('registers', function (Blueprint $table) {
            $table->string('normalized_code')->virtualAs('UPPER(TRIM(code))');
            $table->unique(['outlet_id', 'normalized_code'], 'register_outlet_code_unique');
        });
        Schema::table('pos_kds_station_routes', function (Blueprint $table) {
            // NULL represents a wildcard. A regular unique index would allow duplicates.
            foreach (['outlet_id', 'category_id', 'product_id'] as $column) {
                $table->unsignedBigInteger('scope_'.$column)->virtualAs("COALESCE($column, 0)");
            }
            $table->unique(['tenant_id', 'scope_outlet_id', 'scope_category_id', 'scope_product_id'], 'kds_routing_unique');
        });
        Schema::create('pos_redemptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('kind', 16);
            $table->string('idempotency_key', 100);
            $table->char('request_hash', 64);
            $table->json('result')->nullable();
            $table->timestamp('created_at');
            $table->unique(['tenant_id', 'kind', 'idempotency_key'], 'pos_redemption_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_redemptions');
        Schema::table('pos_kds_station_routes', function (Blueprint $table) {
            $table->dropUnique('kds_routing_unique');
            $table->dropColumn(['scope_outlet_id', 'scope_category_id', 'scope_product_id']);
        });
        Schema::table('registers', function (Blueprint $table) {
            $table->dropUnique('register_outlet_code_unique');
            $table->dropColumn('normalized_code');
        });
    }
};
