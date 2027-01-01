<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_addons')) {
            Schema::create('subscription_addons', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->string('name', 150);
                $table->string('code', 100)->unique();
                $table->string('resource_type', 30); // outlet | staff | register
                $table->unsignedInteger('units_per_quantity')->default(1);
                $table->decimal('monthly_price', 14, 2)->default(0.00);
                $table->decimal('annual_price', 14, 2)->default(0.00);
                $table->char('currency', 3)->default('USD');
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['is_active', 'resource_type'], 'idx_sub_addons_active_type');
            });
        }

        if (! Schema::hasTable('tenant_subscription_addons')) {
            Schema::create('tenant_subscription_addons', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('tenant_subscription_id')->constrained('tenant_subscriptions')->cascadeOnDelete();
                $table->foreignId('subscription_addon_id')->constrained('subscription_addons')->cascadeOnDelete();
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('unit_price', 14, 2)->default(0.00);
                $table->decimal('total_amount', 14, 2)->default(0.00);
                $table->char('currency', 3)->default('USD');
                $table->string('billing_cycle', 20)->default('monthly');
                $table->string('status', 30)->default('pending'); // pending | active | cancelled | expired
                $table->boolean('auto_renew')->default(true);
                $table->boolean('cancel_at_period_end')->default(false);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'status', 'expires_at'], 'idx_tenant_sub_addons_active');
                $table->index(['tenant_subscription_id', 'status'], 'idx_tenant_sub_addons_sub');
            });
        }

        if (! Schema::hasTable('subscription_payment_items')) {
            Schema::create('subscription_payment_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('subscription_payment_id')->constrained('subscription_payments')->cascadeOnDelete();
                $table->foreignId('tenant_subscription_addon_id')->nullable()->constrained('tenant_subscription_addons')->nullOnDelete();
                $table->string('item_type', 30)->default('addon'); // plan | addon
                $table->string('description', 255);
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('unit_price', 14, 2)->default(0.00);
                $table->decimal('total_amount', 14, 2)->default(0.00);
                $table->char('currency', 3)->default('USD');
                $table->timestamp('created_at')->nullable();

                $table->index(['subscription_payment_id', 'item_type'], 'idx_sub_pay_items_payment');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payment_items');
        Schema::dropIfExists('tenant_subscription_addons');
        Schema::dropIfExists('subscription_addons');
    }
};
