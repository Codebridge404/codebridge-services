<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_plans')) {
            $hasPlanType = Schema::hasColumn('subscription_plans', 'plan_type');
            $hasGraceDays = Schema::hasColumn('subscription_plans', 'grace_period_days');

            if (! $hasPlanType || ! $hasGraceDays) {
                Schema::table('subscription_plans', function (Blueprint $table) use ($hasPlanType, $hasGraceDays) {
                    if (! $hasPlanType) {
                        $table->string('plan_type', 20)->nullable()->after('billing_cycle');
                    }
                    if (! $hasGraceDays) {
                        $table->unsignedSmallInteger('grace_period_days')->default(14)->after($hasPlanType ? 'billing_cycle' : 'plan_type');
                    }
                });
            }
        }

        if (Schema::hasTable('tenant_subscriptions')) {
            $hasPlanType = Schema::hasColumn('tenant_subscriptions', 'plan_type');
            $hasGraceEnds = Schema::hasColumn('tenant_subscriptions', 'grace_period_ends_at');
            $hasSuspendedAt = Schema::hasColumn('tenant_subscriptions', 'suspended_at');
            $hasTenantStatusIdx = Schema::hasIndex('tenant_subscriptions', 'idx_tenant_subs_tenant_status');
            $hasStatusGraceIdx = Schema::hasIndex('tenant_subscriptions', 'idx_tenant_subs_status_grace');

            Schema::table('tenant_subscriptions', function (Blueprint $table) use (
                $hasPlanType,
                $hasGraceEnds,
                $hasSuspendedAt,
                $hasTenantStatusIdx,
                $hasStatusGraceIdx
            ) {
                if (! $hasPlanType) {
                    $table->string('plan_type', 20)->nullable()->after('billing_cycle');
                }
                if (! $hasGraceEnds) {
                    $table->timestamp('grace_period_ends_at')->nullable()->after('expires_at');
                }
                if (! $hasSuspendedAt) {
                    $table->timestamp('suspended_at')->nullable()->after('cancelled_at');
                }
                if (! $hasTenantStatusIdx) {
                    $table->index(['tenant_id', 'status'], 'idx_tenant_subs_tenant_status');
                }
                if (! $hasStatusGraceIdx) {
                    $table->index(['status', 'grace_period_ends_at'], 'idx_tenant_subs_status_grace');
                }
            });
        }

        if (! Schema::hasTable('subscription_entitlements')) {
            Schema::create('subscription_entitlements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_subscription_id')
                    ->constrained('tenant_subscriptions')
                    ->cascadeOnDelete();
                $table->string('module_id', 64);
                $table->timestamps();

                $table->foreign('module_id', 'fk_sub_entitlements_module_id')
                    ->references('id')
                    ->on('platform_modules')
                    ->cascadeOnDelete();

                $table->unique(['tenant_subscription_id', 'module_id'], 'uq_sub_entitlements_sub_module');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_entitlements');

        if (Schema::hasTable('tenant_subscriptions')) {
            Schema::table('tenant_subscriptions', function (Blueprint $table) {
                if (Schema::hasIndex('tenant_subscriptions', 'idx_tenant_subs_tenant_status')) {
                    $table->dropIndex('idx_tenant_subs_tenant_status');
                }
                if (Schema::hasIndex('tenant_subscriptions', 'idx_tenant_subs_status_grace')) {
                    $table->dropIndex('idx_tenant_subs_status_grace');
                }
                if (Schema::hasColumn('tenant_subscriptions', 'suspended_at')) {
                    $table->dropColumn('suspended_at');
                }
                if (Schema::hasColumn('tenant_subscriptions', 'plan_type')) {
                    $table->dropColumn('plan_type');
                }
            });
        }

        if (Schema::hasTable('subscription_plans')) {
            Schema::table('subscription_plans', function (Blueprint $table) {
                if (Schema::hasColumn('subscription_plans', 'grace_period_days')) {
                    $table->dropColumn('grace_period_days');
                }
                if (Schema::hasColumn('subscription_plans', 'plan_type')) {
                    $table->dropColumn('plan_type');
                }
            });
        }
    }
};
