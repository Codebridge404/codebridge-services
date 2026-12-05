<?php

use App\Support\SchemaGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! SchemaGuard::hasColumn('users', 'token_version')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('token_version')->default(1)->after('session_inactivity_days');
            });
        }

        if (Schema::hasTable('tenants') && ! SchemaGuard::hasColumn('tenants', 'status_version')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->unsignedBigInteger('status_version')->default(1)->after('status');
            });
        }

        if (Schema::hasTable('platform_maintenance_settings') && ! SchemaGuard::hasColumn('platform_maintenance_settings', 'version')) {
            Schema::table('platform_maintenance_settings', function (Blueprint $table) {
                $table->unsignedBigInteger('version')->default(1)->after('block_mutations');
            });
        }

        if (Schema::hasTable('platform_modules')) {
            Schema::table('platform_modules', function (Blueprint $table) {
                if (! SchemaGuard::hasColumn('platform_modules', 'required_services')) {
                    $table->json('required_services')->nullable()->after('is_core');
                }
                if (! SchemaGuard::hasColumn('platform_modules', 'prerequisites')) {
                    $table->json('prerequisites')->nullable()->after('required_services');
                }
            });
        }

        if (! Schema::hasTable('security_state_outbox')) {
            Schema::create('security_state_outbox', function (Blueprint $table) {
                $table->id();
                $table->uuid('event_uuid')->unique();
                $table->string('entity_type', 32)->index(); // tenant | user | session | maintenance
                $table->string('entity_id', 64)->index();
                $table->unsignedBigInteger('version')->default(1);
                $table->json('payload');
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('dispatched_at')->nullable()->index();
                $table->timestamp('next_retry_at')->nullable()->index();
                $table->timestamps();

                $table->index(['entity_type', 'entity_id', 'version'], 'idx_sec_outbox_entity_ver');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('security_state_outbox');

        if (Schema::hasTable('platform_modules')) {
            Schema::table('platform_modules', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    SchemaGuard::hasColumn('platform_modules', 'required_services') ? 'required_services' : null,
                    SchemaGuard::hasColumn('platform_modules', 'prerequisites') ? 'prerequisites' : null,
                ]));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('platform_maintenance_settings') && SchemaGuard::hasColumn('platform_maintenance_settings', 'version')) {
            Schema::table('platform_maintenance_settings', fn (Blueprint $table) => $table->dropColumn('version'));
        }

        if (Schema::hasTable('tenants') && SchemaGuard::hasColumn('tenants', 'status_version')) {
            Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('status_version'));
        }

        if (Schema::hasTable('users') && SchemaGuard::hasColumn('users', 'token_version')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('token_version'));
        }
    }
};
