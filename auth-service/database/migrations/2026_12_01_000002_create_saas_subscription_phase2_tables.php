<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 2 - Price History, Cost Splits & Attachments Tables
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saas_subscription_price_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->constrained('saas_subscriptions')->cascadeOnDelete();
            $table->decimal('old_amount', 14, 2);
            $table->decimal('new_amount', 14, 2);
            $table->char('currency', 3)->default('USD');
            $table->decimal('variance_pct', 8, 2)->default(0);
            $table->string('source', 30)->default('manual'); // manual, receipt, import
            $table->timestamp('recorded_at')->useCurrent();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'saas_subscription_id'], 'saas_price_hist_tenant_sub_idx');
        });

        Schema::create('saas_subscription_cost_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->constrained('saas_subscriptions')->cascadeOnDelete();
            $table->string('target_type', 30)->default('department'); // department, outlet
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('target_name', 120);
            $table->decimal('split_percentage', 5, 2);
            $table->decimal('allocated_amount', 14, 2);
            $table->timestamps();

            $table->index(['tenant_id', 'saas_subscription_id'], 'saas_splits_tenant_sub_idx');
        });

        Schema::create('saas_subscription_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->constrained('saas_subscriptions')->cascadeOnDelete();
            $table->string('file_name', 255);
            $table->string('file_path', 500);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('file_size');
            $table->string('document_type', 30)->default('contract'); // contract, receipt, other
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'saas_subscription_id'], 'saas_attach_tenant_sub_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_subscription_attachments');
        Schema::dropIfExists('saas_subscription_cost_splits');
        Schema::dropIfExists('saas_subscription_price_histories');
    }
};
