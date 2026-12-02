<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 3-5 - Imports, FX, Ledger, Webhooks, Governance & Enterprise Tables
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saas_subscription_import_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('file_name', 255);
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('skipped_duplicate_count')->default(0);
            $table->string('status', 30)->default('completed'); // completed, rolled_back
            $table->json('imported_subscription_ids')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'saas_imp_tenant_status_idx');
        });

        if (! Schema::hasTable('currency_exchange_rates')) {
            Schema::create('currency_exchange_rates', function (Blueprint $table) {
                $table->id();
                $table->char('base_currency', 3)->default('USD');
                $table->char('target_currency', 3);
                $table->decimal('rate', 18, 6);
                $table->string('source', 60)->default('nbc_reference');
                $table->date('effective_date');
                $table->timestamps();

                $table->unique(['base_currency', 'target_currency', 'effective_date'], 'fx_base_target_date_uniq');
            });
        }

        Schema::create('saas_subscription_ledger_syncs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->constrained('saas_subscriptions')->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3)->default('USD');
            $table->string('payment_method', 60)->default('corporate_card');
            $table->string('reference_no', 120)->nullable();
            $table->string('khqr_md5', 120)->nullable();
            $table->string('status', 30)->default('synced');
            $table->timestamp('synced_at')->useCurrent();
            $table->foreignId('synced_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'saas_subscription_id'], 'saas_ledger_tenant_sub_idx');
        });

        Schema::create('saas_subscription_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->constrained('saas_subscriptions')->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('member_name', 160);
            $table->string('member_email', 190);
            $table->string('seat_status', 30)->default('active'); // active, orphaned, reclaimed
            $table->timestamp('last_active_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'saas_subscription_id', 'seat_status'], 'saas_mem_tenant_sub_status_idx');
        });

        Schema::create('saas_subscription_webhooks', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('channel', 40)->default('custom'); // telegram, slack, zapier, custom
            $table->string('endpoint_url', 500);
            $table->string('secret_key', 120);
            $table->json('events')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_triggered_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'is_active'], 'saas_wh_tenant_active_idx');
        });

        Schema::create('saas_subscription_notice_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->constrained('saas_subscriptions')->cascadeOnDelete();
            $table->unsignedInteger('notice_days_before')->default(30);
            $table->date('opt_out_deadline');
            $table->boolean('auto_renew_locked')->default(true);
            $table->string('status', 30)->default('upcoming'); // upcoming, acknowledged, opted_out
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'opt_out_deadline'], 'saas_notice_tenant_deadline_idx');
        });

        Schema::create('saas_shadow_it_detections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('tool_name', 160);
            $table->string('vendor_domain', 190)->nullable();
            $table->string('detected_source', 40)->default('card_statement'); // card_statement, sso_log
            $table->decimal('monthly_estimated_spend', 14, 2)->default(0);
            $table->unsignedTinyInteger('risk_score')->default(50);
            $table->string('status', 30)->default('pending'); // pending, approved, deprovisioned
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'saas_shadow_tenant_status_idx');
        });

        Schema::create('saas_virtual_cards', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->nullable()->constrained('saas_subscriptions')->nullOnDelete();
            $table->string('vendor_name', 160);
            $table->char('card_last4', 4);
            $table->decimal('monthly_cap', 14, 2);
            $table->decimal('current_month_spend', 14, 2)->default(0);
            $table->char('currency', 3)->default('USD');
            $table->string('status', 30)->default('active'); // active, frozen, cancelled
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'saas_vcard_tenant_status_idx');
        });

        Schema::create('saas_vendor_compliance', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('vendor_name', 160);
            $table->string('vendor_domain', 190)->nullable();
            $table->boolean('soc2_valid')->default(false);
            $table->boolean('iso27001_valid')->default(false);
            $table->boolean('pci_dss_valid')->default(false);
            $table->boolean('gdpr_compliant')->default(false);
            $table->boolean('dpa_signed')->default(false);
            $table->date('dpa_expires_at')->nullable();
            $table->string('risk_tier', 20)->default('low'); // low, medium, high
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'risk_tier'], 'saas_comp_tenant_risk_idx');
        });

        Schema::create('saas_procurement_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('tool_name', 160);
            $table->string('vendor_domain', 190)->nullable();
            $table->string('category', 80)->default('Productivity');
            $table->decimal('estimated_monthly_cost', 14, 2)->default(0);
            $table->unsignedInteger('seats_requested')->default(1);
            $table->text('justification')->nullable();
            $table->string('stage', 40)->default('department_manager'); // department_manager, it_security, finance_director, approved, rejected
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'stage'], 'saas_proc_tenant_stage_idx');
        });

        Schema::create('saas_intercompany_recharges', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->nullable()->constrained('saas_subscriptions')->nullOnDelete();
            $table->string('source_entity', 160);
            $table->string('target_entity', 160);
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3)->default('USD');
            $table->string('debit_note_number', 80);
            $table->string('period_month', 7);
            $table->string('status', 30)->default('issued');
            $table->timestamps();

            $table->index(['tenant_id', 'period_month'], 'saas_ic_tenant_period_idx');
        });

        Schema::create('saas_tax_ledgers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('saas_subscription_id')->nullable()->constrained('saas_subscriptions')->nullOnDelete();
            $table->string('vendor_name', 160);
            $table->boolean('is_offshore')->default(true);
            $table->decimal('gross_amount', 14, 2);
            $table->decimal('vat_rate', 5, 2)->default(10.00);
            $table->decimal('vat_amount', 14, 2)->default(0);
            $table->decimal('wht_rate', 5, 2)->default(14.00);
            $table->decimal('wht_amount', 14, 2)->default(0);
            $table->decimal('net_payable', 14, 2);
            $table->char('currency', 3)->default('USD');
            $table->string('filing_period', 7);
            $table->timestamps();

            $table->index(['tenant_id', 'filing_period'], 'saas_tax_tenant_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_tax_ledgers');
        Schema::dropIfExists('saas_intercompany_recharges');
        Schema::dropIfExists('saas_procurement_requests');
        Schema::dropIfExists('saas_vendor_compliance');
        Schema::dropIfExists('saas_virtual_cards');
        Schema::dropIfExists('saas_shadow_it_detections');
        Schema::dropIfExists('saas_subscription_notice_milestones');
        Schema::dropIfExists('saas_subscription_webhooks');
        Schema::dropIfExists('saas_subscription_members');
        Schema::dropIfExists('saas_subscription_ledger_syncs');
        Schema::dropIfExists('saas_subscription_import_batches');
    }
};
