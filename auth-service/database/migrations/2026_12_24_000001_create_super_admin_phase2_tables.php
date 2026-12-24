<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_retention_policies')) {
            Schema::create('platform_retention_policies', function (Blueprint $table) {
                $table->id();
                $table->string('domain', 64)->unique();
                $table->unsignedInteger('retention_days')->default(90);
                $table->boolean('archive_before_delete')->default(true);
                $table->boolean('is_enabled')->default(true);
                $table->timestamp('last_pruned_at')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('platform_status_incidents')) {
            Schema::create('platform_status_incidents', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->string('title', 160);
                $table->string('service', 64)->default('auth-service');
                $table->string('severity', 20)->default('minor');
                $table->string('status', 30)->default('investigating');
                $table->text('message')->nullable();
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('resolved_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['status', 'started_at'], 'idx_status_incidents_status_started');
            });
        }

        if (! Schema::hasTable('tenant_quota_alerts')) {
            Schema::create('tenant_quota_alerts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('resource', 30);
                $table->unsignedTinyInteger('threshold_pct');
                $table->unsignedInteger('usage_count')->default(0);
                $table->unsignedInteger('limit_count')->default(1);
                $table->string('status', 20)->default('active');
                $table->timestamp('acknowledged_at')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'resource', 'threshold_pct'], 'uq_tenant_quota_alert_key');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_quota_alerts');
        Schema::dropIfExists('platform_status_incidents');
        Schema::dropIfExists('platform_retention_policies');
    }
};
