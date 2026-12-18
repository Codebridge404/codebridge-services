<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: ISSUe-BE-98 & BE-101 - Widen inventory_webhooks.signing_secret for encryption and add created_by to inventory_qc_inspections
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_webhooks')) {
            Schema::table('inventory_webhooks', function (Blueprint $table) {
                $table->text('signing_secret')->change();
            });
        }
        if (Schema::hasTable('inventory_qc_inspections') && ! Schema::hasColumn('inventory_qc_inspections', 'created_by')) {
            Schema::table('inventory_qc_inspections', function (Blueprint $table) {
                $table->unsignedBigInteger('created_by')->nullable()->after('notes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_qc_inspections') && Schema::hasColumn('inventory_qc_inspections', 'created_by')) {
            Schema::table('inventory_qc_inspections', function (Blueprint $table) {
                $table->dropColumn('created_by');
            });
        }
        // Intentionally leave inventory_webhooks.signing_secret as text; shrinking back to
        // VARCHAR(120) truncates encrypted webhook secrets in MySQL strict mode.
    }
};
