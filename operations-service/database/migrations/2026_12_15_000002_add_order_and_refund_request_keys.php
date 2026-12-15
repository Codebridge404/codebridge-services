<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->char('checkout_request_hash', 64)->nullable());
        foreach (['refunds' => 'sale_id', 'online_orders' => 'tenant_id'] as $tableName => $scope) {
            Schema::table($tableName, function (Blueprint $table) use ($scope) {
                $table->string('idempotency_key', 128)->nullable();
                $table->char('request_hash', 64)->nullable();
                $table->unique([$scope, 'idempotency_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('checkout_request_hash'));
        foreach (['refunds' => 'sale_id', 'online_orders' => 'tenant_id'] as $tableName => $scope) {
            Schema::table($tableName, function (Blueprint $table) use ($scope) {
                $table->dropUnique([$scope, 'idempotency_key']);
                $table->dropColumn(['idempotency_key', 'request_hash']);
            });
        }
    }
};
