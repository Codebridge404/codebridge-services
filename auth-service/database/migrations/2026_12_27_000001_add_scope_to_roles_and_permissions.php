<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('roles') && ! Schema::hasColumn('roles', 'scope')) {
            Schema::table('roles', function (Blueprint $table) {
                if (Schema::hasColumn('roles', 'parent_role')) {
                    $table->string('scope', 20)->default('tenant')->index()->after('parent_role');
                } else {
                    $table->string('scope', 20)->default('tenant')->index();
                }
            });
        }

        if (Schema::hasTable('permissions') && ! Schema::hasColumn('permissions', 'scope')) {
            Schema::table('permissions', function (Blueprint $table) {
                if (Schema::hasColumn('permissions', 'group')) {
                    $table->string('scope', 20)->default('tenant')->index()->after('group');
                } else {
                    $table->string('scope', 20)->default('tenant')->index();
                }
            });
        }

        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'scope')) {
            DB::table('roles')
                ->where('slug', 'super_admin')
                ->whereNull('tenant_id')
                ->update(['scope' => 'platform']);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'scope')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->dropIndex(['scope']);
                $table->dropColumn('scope');
            });
        }

        if (Schema::hasTable('permissions') && Schema::hasColumn('permissions', 'scope')) {
            Schema::table('permissions', function (Blueprint $table) {
                $table->dropIndex(['scope']);
                $table->dropColumn('scope');
            });
        }
    }
};
