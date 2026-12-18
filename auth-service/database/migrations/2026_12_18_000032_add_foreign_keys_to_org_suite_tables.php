<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: BE-130-132 - Add foreign keys to org suite tables and file_path to tenant_data_exports
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenant_data_exports') && ! Schema::hasColumn('tenant_data_exports', 'file_path')) {
            Schema::table('tenant_data_exports', function (Blueprint $table) {
                $table->string('file_path', 500)->nullable()->after('record_count');
            });
        }

        if (DB::getDriverName() === 'sqlite' || ! Schema::hasTable('tenants')) {
            return;
        }

        if (Schema::hasTable('org_api_keys') && Schema::hasColumn('org_api_keys', 'tenant_id')) {
            try {
                Schema::table('org_api_keys', function (Blueprint $table) {
                    $table->foreign('tenant_id', 'org_api_keys_tenant_id_foreign')
                        ->references('id')
                        ->on('tenants')
                        ->cascadeOnDelete();
                });
            } catch (Throwable) {
                // Foreign key may already exist
            }
        }

        if (Schema::hasTable('org_webhooks') && Schema::hasColumn('org_webhooks', 'tenant_id')) {
            try {
                Schema::table('org_webhooks', function (Blueprint $table) {
                    $table->foreign('tenant_id', 'org_webhooks_tenant_id_foreign')
                        ->references('id')
                        ->on('tenants')
                        ->cascadeOnDelete();
                });
            } catch (Throwable) {
                // Foreign key may already exist
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            if (Schema::hasTable('org_webhooks')) {
                try {
                    Schema::table('org_webhooks', function (Blueprint $table) {
                        $table->dropForeign('org_webhooks_tenant_id_foreign');
                    });
                } catch (Throwable) {
                    // Ignore if foreign key does not exist
                }
            }

            if (Schema::hasTable('org_api_keys')) {
                try {
                    Schema::table('org_api_keys', function (Blueprint $table) {
                        $table->dropForeign('org_api_keys_tenant_id_foreign');
                    });
                } catch (Throwable) {
                    // Ignore if foreign key does not exist
                }
            }
        }

        if (Schema::hasTable('tenant_data_exports') && Schema::hasColumn('tenant_data_exports', 'file_path')) {
            Schema::table('tenant_data_exports', function (Blueprint $table) {
                $table->dropColumn('file_path');
            });
        }
    }
};
