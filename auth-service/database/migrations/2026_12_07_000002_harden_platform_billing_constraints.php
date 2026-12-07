<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_payments')) {
            Schema::table('subscription_payments', function (Blueprint $table) {
                $table->unique(['provider_account_id', 'merchant_reference'], 'uq_sub_payments_provider_merchant_ref');
                $table->index(['tenant_subscription_id', 'status'], 'idx_sub_payments_sub_status');
            });
        }

        if (Schema::hasTable('subscription_payment_webhook_events')) {
            Schema::table('subscription_payment_webhook_events', function (Blueprint $table) {
                if (! Schema::hasColumn('subscription_payment_webhook_events', 'subscription_payment_id')) {
                    $table->foreignId('subscription_payment_id')
                        ->nullable()
                        ->after('provider_account_id')
                        ->constrained('subscription_payments')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('subscription_payment_webhook_events', 'attempts')) {
                    $table->unsignedInteger('attempts')->default(0)->after('status');
                }
                $table->unique(['provider_account_id', 'event_id'], 'uq_sub_webhook_provider_event');
            });
        }

        if (Schema::hasTable('subscription_billing_events')) {
            Schema::table('subscription_billing_events', function (Blueprint $table) {
                if (! Schema::hasColumn('subscription_billing_events', 'subscription_payment_id')) {
                    $table->foreignId('subscription_payment_id')
                        ->nullable()
                        ->after('tenant_subscription_id')
                        ->constrained('subscription_payments')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('subscription_billing_events', 'amount')) {
                    $table->decimal('amount', 14, 2)->nullable()->after('event_type');
                }
                if (! Schema::hasColumn('subscription_billing_events', 'currency')) {
                    $table->char('currency', 3)->nullable()->after('amount');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subscription_billing_events')) {
            Schema::table('subscription_billing_events', function (Blueprint $table) {
                if (Schema::hasColumn('subscription_billing_events', 'subscription_payment_id')) {
                    $table->dropConstrainedForeignId('subscription_payment_id');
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
                $table->dropUnique('uq_sub_webhook_provider_event');
                if (Schema::hasColumn('subscription_payment_webhook_events', 'subscription_payment_id')) {
                    $table->dropConstrainedForeignId('subscription_payment_id');
                }
                if (Schema::hasColumn('subscription_payment_webhook_events', 'attempts')) {
                    $table->dropColumn('attempts');
                }
            });
        }

        if (Schema::hasTable('subscription_payments')) {
            Schema::table('subscription_payments', function (Blueprint $table) {
                $table->dropUnique('uq_sub_payments_provider_merchant_ref');
                $table->dropIndex('idx_sub_payments_sub_status');
            });
        }
    }
};
