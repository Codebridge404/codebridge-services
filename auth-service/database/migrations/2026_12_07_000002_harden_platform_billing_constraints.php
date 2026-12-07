<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_payments')) {
            $hasUnique = Schema::hasIndex('subscription_payments', 'uq_sub_payments_provider_merchant_ref');
            $hasSubIdx = Schema::hasIndex('subscription_payments', 'idx_sub_payments_sub_status');

            if (! $hasUnique || ! $hasSubIdx) {
                Schema::table('subscription_payments', function (Blueprint $table) use ($hasUnique, $hasSubIdx) {
                    if (! $hasUnique) {
                        $table->unique(['provider_account_id', 'merchant_reference'], 'uq_sub_payments_provider_merchant_ref');
                    }
                    if (! $hasSubIdx) {
                        $table->index(['tenant_subscription_id', 'status'], 'idx_sub_payments_sub_status');
                    }
                });
            }
        }

        if (Schema::hasTable('subscription_payment_webhook_events')) {
            $hasPayCol = Schema::hasColumn('subscription_payment_webhook_events', 'subscription_payment_id');
            $hasAttemptsCol = Schema::hasColumn('subscription_payment_webhook_events', 'attempts');
            $hasEventIdx = Schema::hasIndex('subscription_payment_webhook_events', 'uq_sub_webhook_provider_event');
            $hasFk = Schema::hasIndex('subscription_payment_webhook_events', 'fk_sub_webhook_payment_id');

            Schema::table('subscription_payment_webhook_events', function (Blueprint $table) use ($hasPayCol, $hasAttemptsCol, $hasEventIdx, $hasFk) {
                if (! $hasPayCol) {
                    $table->unsignedBigInteger('subscription_payment_id')->nullable()->after('provider_account_id');
                }
                if (! $hasFk) {
                    $table->foreign('subscription_payment_id', 'fk_sub_webhook_payment_id')
                        ->references('id')
                        ->on('subscription_payments')
                        ->nullOnDelete();
                }
                if (! $hasAttemptsCol) {
                    $table->unsignedInteger('attempts')->default(0)->after('status');
                }
                if (! $hasEventIdx) {
                    $table->unique(['provider_account_id', 'event_id'], 'uq_sub_webhook_provider_event');
                }
            });
        }

        if (Schema::hasTable('subscription_billing_events')) {
            $hasPayCol = Schema::hasColumn('subscription_billing_events', 'subscription_payment_id');
            $hasAmountCol = Schema::hasColumn('subscription_billing_events', 'amount');
            $hasCurrencyCol = Schema::hasColumn('subscription_billing_events', 'currency');
            $hasFk = Schema::hasIndex('subscription_billing_events', 'fk_sub_billing_payment_id');

            Schema::table('subscription_billing_events', function (Blueprint $table) use ($hasPayCol, $hasAmountCol, $hasCurrencyCol, $hasFk) {
                if (! $hasPayCol) {
                    $table->unsignedBigInteger('subscription_payment_id')->nullable()->after('tenant_subscription_id');
                }
                if (! $hasFk) {
                    $table->foreign('subscription_payment_id', 'fk_sub_billing_payment_id')
                        ->references('id')
                        ->on('subscription_payments')
                        ->nullOnDelete();
                }
                if (! $hasAmountCol) {
                    $table->decimal('amount', 14, 2)->nullable()->after('event_type');
                }
                if (! $hasCurrencyCol) {
                    $table->char('currency', 3)->nullable()->after('amount');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subscription_billing_events')) {
            Schema::table('subscription_billing_events', function (Blueprint $table) {
                if (Schema::hasIndex('subscription_billing_events', 'fk_sub_billing_payment_id')) {
                    $table->dropForeign('fk_sub_billing_payment_id');
                }
                if (Schema::hasColumn('subscription_billing_events', 'subscription_payment_id')) {
                    $table->dropColumn('subscription_payment_id');
                }
                if (Schema::hasColumn('subscription_billing_events', 'amount')) {
                    $table->dropColumn('amount');
                }
                if (Schema::hasColumn('subscription_billing_events', 'currency')) {
                    $table->dropColumn('currency');
                }
            });
        }

        if (Schema::hasTable('subscription_payment_webhook_events')) {
            Schema::table('subscription_payment_webhook_events', function (Blueprint $table) {
                if (Schema::hasIndex('subscription_payment_webhook_events', 'uq_sub_webhook_provider_event')) {
                    $table->dropUnique('uq_sub_webhook_provider_event');
                }
                if (Schema::hasIndex('subscription_payment_webhook_events', 'fk_sub_webhook_payment_id')) {
                    $table->dropForeign('fk_sub_webhook_payment_id');
                }
                if (Schema::hasColumn('subscription_payment_webhook_events', 'subscription_payment_id')) {
                    $table->dropColumn('subscription_payment_id');
                }
                if (Schema::hasColumn('subscription_payment_webhook_events', 'attempts')) {
                    $table->dropColumn('attempts');
                }
            });
        }

        if (Schema::hasTable('subscription_payments')) {
            Schema::table('subscription_payments', function (Blueprint $table) {
                if (Schema::hasIndex('subscription_payments', 'uq_sub_payments_provider_merchant_ref')) {
                    $table->dropUnique('uq_sub_payments_provider_merchant_ref');
                }
                if (Schema::hasIndex('subscription_payments', 'idx_sub_payments_sub_status')) {
                    $table->dropIndex('idx_sub_payments_sub_status');
                }
            });
        }
    }
};
