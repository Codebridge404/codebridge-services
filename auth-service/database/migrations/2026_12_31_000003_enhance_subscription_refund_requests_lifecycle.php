<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_refund_requests')) {
            return;
        }

        $hasRefundRef = Schema::hasColumn('subscription_refund_requests', 'refund_reference');
        $hasOriginalAmount = Schema::hasColumn('subscription_refund_requests', 'original_amount');
        $hasRefundedAmount = Schema::hasColumn('subscription_refund_requests', 'refunded_amount');
        $hasRejectionReason = Schema::hasColumn('subscription_refund_requests', 'rejection_reason');
        $hasIdempotency = Schema::hasColumn('subscription_refund_requests', 'idempotency_key');
        $hasProcessedAt = Schema::hasColumn('subscription_refund_requests', 'processed_at');
        $hasCompletedAt = Schema::hasColumn('subscription_refund_requests', 'completed_at');

        Schema::table('subscription_refund_requests', function (Blueprint $table) use (
            $hasRefundRef,
            $hasOriginalAmount,
            $hasRefundedAmount,
            $hasRejectionReason,
            $hasIdempotency,
            $hasProcessedAt,
            $hasCompletedAt
        ) {
            if (! $hasRefundRef) {
                $table->string('refund_reference', 100)->nullable()->unique()->after('uuid');
            }
            if (! $hasOriginalAmount) {
                $table->decimal('original_amount', 14, 2)->default(0.00)->after('refund_type');
            }
            if (! $hasRefundedAmount) {
                $table->decimal('refunded_amount', 14, 2)->default(0.00)->after('approved_amount');
            }
            if (! $hasRejectionReason) {
                $table->text('rejection_reason')->nullable()->after('admin_notes');
            }
            if (! $hasIdempotency) {
                $table->string('idempotency_key', 150)->nullable()->unique()->after('rejection_reason');
            }
            if (! $hasProcessedAt) {
                $table->timestamp('processed_at')->nullable()->after('reviewed_at');
            }
            if (! $hasCompletedAt) {
                $table->timestamp('completed_at')->nullable()->after('processed_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('subscription_refund_requests')) {
            return;
        }

        Schema::table('subscription_refund_requests', function (Blueprint $table) {
            foreach ([
                'completed_at',
                'processed_at',
                'idempotency_key',
                'rejection_reason',
                'refunded_amount',
                'original_amount',
                'refund_reference',
            ] as $col) {
                if (Schema::hasColumn('subscription_refund_requests', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
