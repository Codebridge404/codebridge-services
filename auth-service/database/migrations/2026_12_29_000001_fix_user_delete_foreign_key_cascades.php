<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-29
 * Task: Fix ON DELETE RESTRICT/NO ACTION foreign keys blocking user account deletion
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // 1. user_sessions.user_id: RESTRICT -> CASCADE
        if (Schema::hasTable('user_sessions') && $this->foreignKeyExists('user_sessions', 'user_sessions_user_foreign')) {
            Schema::table('user_sessions', function (Blueprint $table) {
                $table->dropForeign('user_sessions_user_foreign');
                $table->foreign('user_id', 'user_sessions_user_foreign')
                    ->references('id')
                    ->on('users')
                    ->onDelete('cascade');
            });
        }

        // 2. security_events.user_id: RESTRICT -> SET NULL (preserve security history)
        if (Schema::hasTable('security_events') && $this->foreignKeyExists('security_events', 'security_events_user_id_foreign')) {
            Schema::table('security_events', function (Blueprint $table) {
                $table->dropForeign('security_events_user_id_foreign');
                $table->foreign('user_id', 'security_events_user_id_foreign')
                    ->references('id')
                    ->on('users')
                    ->onDelete('set null');
            });
        }

        // 3. Smoke test tables: NO ACTION -> SET NULL (preserve historical test runs)
        $smokeTestFks = [
            ['table' => 'smoke_test_attachments', 'column' => 'user_id', 'constraint' => 'smoke_test_attachments_user_id_foreign', 'makeNullable' => true],
            ['table' => 'smoke_test_comments', 'column' => 'user_id', 'constraint' => 'smoke_test_comments_user_id_foreign', 'makeNullable' => true],
            ['table' => 'smoke_test_results', 'column' => 'assignee_id', 'constraint' => 'smoke_test_results_assignee_id_foreign', 'makeNullable' => false],
            ['table' => 'smoke_test_results', 'column' => 'recorded_by', 'constraint' => 'smoke_test_results_recorded_by_foreign', 'makeNullable' => false],
            ['table' => 'smoke_test_runs', 'column' => 'creator_id', 'constraint' => 'smoke_test_runs_creator_id_foreign', 'makeNullable' => true],
            ['table' => 'smoke_test_runs', 'column' => 'finalized_by', 'constraint' => 'smoke_test_runs_finalized_by_foreign', 'makeNullable' => false],
            ['table' => 'smoke_test_runs', 'column' => 'tester_id', 'constraint' => 'smoke_test_runs_tester_id_foreign', 'makeNullable' => true],
        ];

        foreach ($smokeTestFks as $fk) {
            if (! Schema::hasTable($fk['table']) || ! $this->foreignKeyExists($fk['table'], $fk['constraint'])) {
                continue;
            }

            Schema::table($fk['table'], function (Blueprint $table) use ($fk) {
                $table->dropForeign($fk['constraint']);
                if ($fk['makeNullable']) {
                    $table->unsignedBigInteger($fk['column'])->nullable()->change();
                }
                $table->foreign($fk['column'], $fk['constraint'])
                    ->references('id')
                    ->on('users')
                    ->onDelete('set null');
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        if (Schema::hasTable('user_sessions') && $this->foreignKeyExists('user_sessions', 'user_sessions_user_foreign')) {
            Schema::table('user_sessions', function (Blueprint $table) {
                $table->dropForeign('user_sessions_user_foreign');
                $table->foreign('user_id', 'user_sessions_user_foreign')
                    ->references('id')
                    ->on('users')
                    ->onDelete('restrict');
            });
        }

        if (Schema::hasTable('security_events') && $this->foreignKeyExists('security_events', 'security_events_user_id_foreign')) {
            Schema::table('security_events', function (Blueprint $table) {
                $table->dropForeign('security_events_user_id_foreign');
                $table->foreign('user_id', 'security_events_user_id_foreign')
                    ->references('id')
                    ->on('users')
                    ->onDelete('restrict');
            });
        }
    }

    private function foreignKeyExists(string $table, string $constraintName): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraintName)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();
    }
};
