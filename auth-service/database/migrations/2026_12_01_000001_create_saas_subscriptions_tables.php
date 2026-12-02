<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - Core SaaS Subscriptions Tables
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('saas_subscription_catalog', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('domain', 190)->unique();
            $table->string('logo_url', 500)->nullable();
            $table->string('category', 80)->default('Productivity');
            $table->string('cancellation_url', 500)->nullable();
            $table->string('default_interval', 20)->default('monthly');
            $table->boolean('is_verified')->default(true);
            $table->timestamps();
        });

        Schema::create('saas_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('outlet_id')->nullable()->index();
            $table->foreignId('catalog_id')->nullable()->constrained('saas_subscription_catalog')->nullOnDelete();
            $table->string('name', 160);
            $table->string('vendor_domain', 190)->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->string('category', 80)->default('Productivity');
            $table->decimal('amount', 14, 2)->default(0);
            $table->char('currency', 3)->default('USD');
            $table->string('billing_interval', 20)->default('monthly'); // weekly, monthly, quarterly, annual
            $table->unsignedTinyInteger('billing_anchor_day')->nullable();
            $table->date('start_date');
            $table->date('next_renewal_date');
            $table->date('trial_ends_at')->nullable();
            $table->string('payment_method', 80)->nullable();
            $table->unsignedInteger('seats_purchased')->default(1);
            $table->unsignedInteger('seats_assigned')->default(1);
            $table->unsignedTinyInteger('rating')->nullable();
            $table->string('status', 30)->default('active'); // active, trial, paused, cancelled, expired
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status', 'next_renewal_date'], 'saas_subs_tenant_status_renewal_idx');
            $table->index(['tenant_id', 'category'], 'saas_subs_tenant_category_idx');
        });

        Schema::create('saas_subscription_notification_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->constrained('saas_subscriptions')->cascadeOnDelete();
            $table->string('channel', 30)->default('in_app'); // in_app, email, web_push
            $table->string('alert_type', 30); // renewal_14d, renewal_7d, renewal_3d, renewal_1d, trial_expiry
            $table->date('target_date');
            $table->string('idempotency_key', 120)->unique();
            $table->string('status', 30)->default('sent');
            $table->json('payload')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'target_date'], 'saas_sub_notif_tenant_date_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_subscription_notification_logs');
        Schema::dropIfExists('saas_subscriptions');
        Schema::dropIfExists('saas_subscription_catalog');
    }
};
