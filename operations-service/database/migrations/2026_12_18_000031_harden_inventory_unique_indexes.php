<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: BE-104 & BE-116 - Scope inv_st_line_uq by tenant_id and add status column to inventory_landed_costs
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_stocktake_lines')) {
            if (! Schema::hasIndex('inventory_stocktake_lines', 'inv_st_line_session_idx')) {
                Schema::table('inventory_stocktake_lines', function (Blueprint $table) {
                    $table->index('session_id', 'inv_st_line_session_idx');
                });
            }
            if (Schema::hasIndex('inventory_stocktake_lines', 'inv_st_line_uq')) {
                Schema::table('inventory_stocktake_lines', function (Blueprint $table) {
                    $table->dropUnique('inv_st_line_uq');
                });
            }
            if (! Schema::hasIndex('inventory_stocktake_lines', 'inv_st_line_uq')) {
                Schema::table('inventory_stocktake_lines', function (Blueprint $table) {
                    $table->unique(['tenant_id', 'session_id', 'product_id'], 'inv_st_line_uq');
                });
            }
        }

        if (Schema::hasTable('inventory_landed_costs') && ! Schema::hasColumn('inventory_landed_costs', 'status')) {
            Schema::table('inventory_landed_costs', function (Blueprint $table) {
                $table->string('status', 20)->default('recorded')->after('allocation_method');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_landed_costs') && Schema::hasColumn('inventory_landed_costs', 'status')) {
            Schema::table('inventory_landed_costs', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }

        if (Schema::hasTable('inventory_stocktake_lines')) {
            if (! Schema::hasIndex('inventory_stocktake_lines', 'inv_st_line_session_idx')) {
                Schema::table('inventory_stocktake_lines', function (Blueprint $table) {
                    $table->index('session_id', 'inv_st_line_session_idx');
                });
            }
            if (Schema::hasIndex('inventory_stocktake_lines', 'inv_st_line_uq')) {
                Schema::table('inventory_stocktake_lines', function (Blueprint $table) {
                    $table->dropUnique('inv_st_line_uq');
                });
            }
            Schema::table('inventory_stocktake_lines', function (Blueprint $table) {
                $table->unique(['session_id', 'product_id'], 'inv_st_line_uq');
            });
            if (Schema::hasIndex('inventory_stocktake_lines', 'inv_st_line_session_idx')) {
                Schema::table('inventory_stocktake_lines', function (Blueprint $table) {
                    $table->dropIndex('inv_st_line_session_idx');
                });
            }
        }
    }
};
