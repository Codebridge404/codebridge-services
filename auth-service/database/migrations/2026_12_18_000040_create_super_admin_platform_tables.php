<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: SuperAdmin-Platform - Feature flags, platform backup runs & payment review notes
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_feature_flags')) {
            Schema::create('platform_feature_flags', function (Blueprint $table) {
                $table->id();
                $table->string('key', 80)->unique();
                $table->string('name', 120);
                $table->text('description')->nullable();
                $table->boolean('is_enabled')->default(false);
                $table->unsignedTinyInteger('rollout_pct')->default(0);
                $table->json('target_tiers')->nullable();
                $table->json('target_tenant_ids')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('platform_backup_runs')) {
            Schema::create('platform_backup_runs', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('service', 40);
                $table->string('backup_type', 30)->default('manual');
                $table->string('status', 20)->default('queued');
                $table->string('file_path', 500)->nullable();
                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->string('sha256', 64)->nullable();
                $table->text('error_message')->nullable();
                $table->unsignedBigInteger('triggered_by')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('subscription_payments') && ! Schema::hasColumn('subscription_payments', 'notes')) {
            Schema::table('subscription_payments', function (Blueprint $table) {
                $table->text('notes')->nullable()->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subscription_payments') && Schema::hasColumn('subscription_payments', 'notes')) {
            Schema::table('subscription_payments', function (Blueprint $table) {
                $table->dropColumn('notes');
            });
        }

        Schema::dropIfExists('platform_backup_runs');
        Schema::dropIfExists('platform_feature_flags');
    }
};
