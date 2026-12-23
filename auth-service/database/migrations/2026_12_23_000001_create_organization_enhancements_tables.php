<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('outlet_operating_hours')) {
            Schema::create('outlet_operating_hours', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('outlet_id')->unique()->constrained('outlets')->cascadeOnDelete();
                $table->string('timezone', 64)->default('Asia/Phnom_Penh');
                $table->json('weekly_hours');
                $table->json('holiday_closures')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'outlet_id'], 'idx_outlet_hours_tenant_outlet');
            });
        }

        if (! Schema::hasTable('organization_approval_rules')) {
            Schema::create('organization_approval_rules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
                $table->json('rules_json');
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('organization_document_templates')) {
            Schema::create('organization_document_templates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
                $table->json('templates_json');
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('organization_scheduled_reports')) {
            Schema::create('organization_scheduled_reports', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('name', 160);
                $table->string('report_type', 64);
                $table->string('frequency', 20)->default('weekly');
                $table->unsignedTinyInteger('day_of_week')->nullable();
                $table->string('send_time', 10)->default('08:00');
                $table->json('recipients');
                $table->json('outlet_ids')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_sent_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'is_active'], 'idx_org_sched_reports_tenant_active');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_scheduled_reports');
        Schema::dropIfExists('organization_document_templates');
        Schema::dropIfExists('organization_approval_rules');
        Schema::dropIfExists('outlet_operating_hours');
    }
};
