<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenant_subscriptions')) {
            Schema::table('tenant_subscriptions', function (Blueprint $table) {
                if (! Schema::hasColumn('tenant_subscriptions', 'promo_code_id')) {
                    $table->unsignedBigInteger('promo_code_id')->nullable()->after('plan_id');
                }
                if (! Schema::hasColumn('tenant_subscriptions', 'discount_amount')) {
                    $table->decimal('discount_amount', 14, 2)->default(0.00)->after('agreed_price');
                }
                if (! Schema::hasColumn('tenant_subscriptions', 'grace_period_ends_at')) {
                    $table->timestamp('grace_period_ends_at')->nullable()->after('expires_at');
                }
                if (! Schema::hasColumn('tenant_subscriptions', 'last_reminder_sent_at')) {
                    $table->timestamp('last_reminder_sent_at')->nullable()->after('grace_period_ends_at');
                }
                if (! Schema::hasColumn('tenant_subscriptions', 'last_reminder_type')) {
                    $table->string('last_reminder_type', 30)->nullable()->after('last_reminder_sent_at');
                }
            });
        }

        if (! Schema::hasTable('platform_promo_codes')) {
            Schema::create('platform_promo_codes', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->string('code', 50)->unique();
                $table->string('name', 150);
                $table->text('description')->nullable();
                $table->string('discount_type', 20)->default('percentage'); // percentage | fixed
                $table->decimal('discount_value', 14, 2);
                $table->char('currency', 3)->default('USD');
                $table->json('eligible_plan_ids')->nullable();
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->unsignedInteger('max_total_uses')->nullable();
                $table->unsignedInteger('max_uses_per_tenant')->default(1);
                $table->unsignedInteger('times_used')->default(0);
                $table->boolean('applies_to_renewals')->default(false);
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['is_active', 'expires_at'], 'idx_promo_active_expires');
            });
        }

        if (! Schema::hasTable('platform_promo_redemptions')) {
            Schema::create('platform_promo_redemptions', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('promo_code_id')->constrained('platform_promo_codes')->cascadeOnDelete();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('tenant_subscription_id')->nullable()->constrained('tenant_subscriptions')->nullOnDelete();
                $table->foreignId('subscription_payment_id')->nullable()->constrained('subscription_payments')->nullOnDelete();
                $table->decimal('discount_amount', 14, 2)->default(0.00);
                $table->char('currency', 3)->default('USD');
                $table->string('status', 30)->default('reserved'); // reserved | redeemed | released
                $table->timestamp('redeemed_at')->nullable();
                $table->timestamps();

                $table->index(['promo_code_id', 'tenant_id', 'status'], 'idx_promo_redemption_tenant');
            });
        }

        if (! Schema::hasTable('platform_delivery_logs')) {
            Schema::create('platform_delivery_logs', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->string('direction', 20)->default('outbound'); // inbound | outbound
                $table->string('provider', 50); // aba_payway | bakong_khqr | telegram | smtp | slack | webhook
                $table->string('event_type', 100);
                $table->string('status', 30)->default('pending'); // pending | sent | delivered | failed | unknown | replayed
                $table->unsignedInteger('attempts')->default(1);
                $table->unsignedInteger('latency_ms')->nullable();
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->string('destination_masked', 255)->nullable();
                $table->json('sanitized_payload')->nullable();
                $table->text('last_error')->nullable();
                $table->string('source_table', 80)->nullable();
                $table->unsignedBigInteger('source_id')->nullable();
                $table->string('idempotency_key', 120)->nullable()->index();
                $table->string('request_id', 64)->nullable();
                $table->string('trace_id', 64)->nullable();
                $table->unsignedBigInteger('replayed_by')->nullable();
                $table->timestamp('replayed_at')->nullable();
                $table->timestamps();

                $table->index(['provider', 'direction', 'status'], 'idx_delivery_provider_dir_status');
                $table->index(['created_at'], 'idx_delivery_created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_delivery_logs');
        Schema::dropIfExists('platform_promo_redemptions');
        Schema::dropIfExists('platform_promo_codes');

        if (Schema::hasTable('tenant_subscriptions')) {
            Schema::table('tenant_subscriptions', function (Blueprint $table) {
                foreach (['promo_code_id', 'discount_amount', 'grace_period_ends_at', 'last_reminder_sent_at', 'last_reminder_type'] as $col) {
                    if (Schema::hasColumn('tenant_subscriptions', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
