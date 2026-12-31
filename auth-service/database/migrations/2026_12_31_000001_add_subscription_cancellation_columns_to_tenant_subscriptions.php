<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tenant_subscriptions')) {
            return;
        }

        $hasCancelAtEnd = Schema::hasColumn('tenant_subscriptions', 'cancel_at_period_end');
        $hasCancelRequestedAt = Schema::hasColumn('tenant_subscriptions', 'cancel_requested_at');
        $hasCancelRequestedBy = Schema::hasColumn('tenant_subscriptions', 'cancel_requested_by');
        $hasCancelReason = Schema::hasColumn('tenant_subscriptions', 'cancellation_reason');
        $hasCancelFeedback = Schema::hasColumn('tenant_subscriptions', 'cancellation_feedback');
        $hasCancelledAt = Schema::hasColumn('tenant_subscriptions', 'cancelled_at');
        $hasCancelIndex = Schema::hasIndex('tenant_subscriptions', 'idx_tenant_subs_cancel_expires');

        Schema::table('tenant_subscriptions', function (Blueprint $table) use (
            $hasCancelAtEnd,
            $hasCancelRequestedAt,
            $hasCancelRequestedBy,
            $hasCancelReason,
            $hasCancelFeedback,
            $hasCancelledAt,
            $hasCancelIndex
        ) {
            if (! $hasCancelAtEnd) {
                $table->boolean('cancel_at_period_end')->default(false)->after('status');
            }
            if (! $hasCancelRequestedAt) {
                $table->timestamp('cancel_requested_at')->nullable()->after('cancel_at_period_end');
            }
            if (! $hasCancelRequestedBy) {
                $table->unsignedBigInteger('cancel_requested_by')->nullable()->after('cancel_requested_at');
            }
            if (! $hasCancelReason) {
                $table->string('cancellation_reason', 100)->nullable()->after('cancel_requested_by');
            }
            if (! $hasCancelFeedback) {
                $table->text('cancellation_feedback')->nullable()->after('cancellation_reason');
            }
            if (! $hasCancelledAt) {
                $table->timestamp('cancelled_at')->nullable()->after('expires_at');
            }
            if (! $hasCancelIndex) {
                $table->index(
                    ['status', 'cancel_at_period_end', 'expires_at'],
                    'idx_tenant_subs_cancel_expires'
                );
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('tenant_subscriptions')) {
            return;
        }

        Schema::table('tenant_subscriptions', function (Blueprint $table) {
            if (Schema::hasIndex('tenant_subscriptions', 'idx_tenant_subs_cancel_expires')) {
                $table->dropIndex('idx_tenant_subs_cancel_expires');
            }
            foreach ([
                'cancellation_feedback',
                'cancellation_reason',
                'cancel_requested_by',
                'cancel_requested_at',
                'cancel_at_period_end',
            ] as $column) {
                if (Schema::hasColumn('tenant_subscriptions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
