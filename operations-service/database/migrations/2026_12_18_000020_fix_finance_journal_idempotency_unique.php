<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: ISSUe-BE-71 - Replace global finance_journals.idempotency_key unique with composite (tenant_id, idempotency_key)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('finance_journals')) {
            Schema::table('finance_journals', function (Blueprint $table) {
                $table->dropUnique(['idempotency_key']);
                $table->unique(['tenant_id', 'idempotency_key'], 'fin_journal_idem_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('finance_journals')) {
            Schema::table('finance_journals', function (Blueprint $table) {
                $table->dropUnique('fin_journal_idem_unique');
                $table->unique('idempotency_key');
            });
        }
    }
};
