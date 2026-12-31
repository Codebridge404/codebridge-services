<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_refund_requests')) {
            return;
        }

        Schema::create('subscription_refund_requests', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('tenant_subscription_id')->constrained('tenant_subscriptions')->cascadeOnDelete();
            $table->foreignId('subscription_payment_id')->constrained('subscription_payments')->cascadeOnDelete();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('refund_type', 20)->default('full'); // full | partial
            $table->decimal('requested_amount', 14, 2);
            $table->decimal('approved_amount', 14, 2)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->string('reason', 100);
            $table->text('details')->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('provider_reference', 120)->nullable();
            $table->text('admin_notes')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at'], 'idx_refund_req_tenant_status');
            $table->index(['subscription_payment_id', 'status'], 'idx_refund_req_payment_status');
            $table->index(['status', 'created_at'], 'idx_refund_req_status_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_refund_requests');
    }
};
