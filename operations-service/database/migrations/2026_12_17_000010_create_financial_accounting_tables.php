<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: Financial-Phases-1-5 - Complete Double-Entry Accounting Schema Migration
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('finance_settings')) {
            Schema::create('finance_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->unique();
                $table->unsignedTinyInteger('fiscal_year_start_month')->default(1);
                $table->string('base_currency', 10)->default('USD');
                $table->decimal('exchange_rate_khr', 10, 2)->default(4100.00);
                $table->decimal('vat_rate', 5, 2)->default(10.00);
                $table->decimal('ptoi_rate', 5, 2)->default(1.00);
                $table->decimal('wht_rate', 5, 2)->default(15.00);
                $table->decimal('approval_threshold', 14, 2)->default(1000.00);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('finance_periods')) {
            Schema::create('finance_periods', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedSmallInteger('year');
                $table->unsignedTinyInteger('month');
                $table->date('start_date');
                $table->date('end_date');
                $table->string('status', 20)->default('open'); // open, closed
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'year', 'month'], 'fin_period_unique');
            });
        }

        if (! Schema::hasTable('finance_accounts')) {
            Schema::create('finance_accounts', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('parent_id')->nullable()->index();
                $table->string('code', 30);
                $table->string('name', 160);
                $table->string('name_km', 160)->nullable();
                $table->string('type', 30); // asset, liability, equity, revenue, expense
                $table->string('normal_balance', 10)->default('debit'); // debit, credit
                $table->string('currency', 10)->default('USD');
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->string('description', 500)->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'code'], 'fin_account_code_unique');
            });
        }

        if (! Schema::hasTable('finance_journals')) {
            Schema::create('finance_journals', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('outlet_id')->nullable()->index();
                $table->string('voucher_number', 60);
                $table->date('entry_date');
                $table->string('reference', 120)->nullable();
                $table->string('description', 500);
                $table->string('currency', 10)->default('USD');
                $table->decimal('exchange_rate', 10, 2)->default(4100.00);
                $table->decimal('total_debit', 14, 2)->default(0);
                $table->decimal('total_credit', 14, 2)->default(0);
                $table->string('status', 20)->default('draft'); // draft, posted, reversed
                $table->string('source_type', 60)->default('manual');
                $table->string('source_id', 80)->nullable();
                $table->string('idempotency_key', 120)->nullable()->unique();
                $table->unsignedBigInteger('reversal_of_id')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('posted_by')->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'voucher_number'], 'fin_voucher_unique');
                $table->index(['tenant_id', 'entry_date']);
                $table->index(['tenant_id', 'status']);
            });
        }

        if (! Schema::hasTable('finance_journal_lines')) {
            Schema::create('finance_journal_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->foreignId('journal_id')->constrained('finance_journals')->cascadeOnDelete();
                $table->foreignId('account_id')->constrained('finance_accounts')->restrictOnDelete();
                $table->string('description', 300)->nullable();
                $table->decimal('debit', 14, 2)->default(0);
                $table->decimal('credit', 14, 2)->default(0);
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'account_id']);
            });
        }

        if (! Schema::hasTable('finance_invoices')) {
            Schema::create('finance_invoices', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->string('invoice_number', 60);
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->string('customer_name', 180);
                $table->string('customer_email', 180)->nullable();
                $table->date('issue_date');
                $table->date('due_date');
                $table->string('currency', 10)->default('USD');
                $table->decimal('subtotal', 14, 2)->default(0);
                $table->decimal('tax_rate', 5, 2)->default(0);
                $table->decimal('tax_total', 14, 2)->default(0);
                $table->decimal('grand_total', 14, 2)->default(0);
                $table->decimal('paid_amount', 14, 2)->default(0);
                $table->string('status', 20)->default('draft'); // draft, sent, partial, paid, void
                $table->unsignedBigInteger('journal_id')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'invoice_number'], 'fin_inv_num_unique');
                $table->index(['tenant_id', 'due_date']);
            });
        }

        if (! Schema::hasTable('finance_invoice_lines')) {
            Schema::create('finance_invoice_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('invoice_id')->constrained('finance_invoices')->cascadeOnDelete();
                $table->string('description', 300);
                $table->decimal('quantity', 12, 2)->default(1);
                $table->decimal('unit_price', 14, 2)->default(0);
                $table->decimal('line_total', 14, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('finance_bills')) {
            Schema::create('finance_bills', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->string('bill_number', 60);
                $table->unsignedBigInteger('supplier_id')->nullable();
                $table->string('supplier_name', 180);
                $table->unsignedBigInteger('purchase_order_id')->nullable();
                $table->date('bill_date');
                $table->date('due_date');
                $table->string('currency', 10)->default('USD');
                $table->decimal('subtotal', 14, 2)->default(0);
                $table->decimal('tax_total', 14, 2)->default(0);
                $table->decimal('grand_total', 14, 2)->default(0);
                $table->decimal('paid_amount', 14, 2)->default(0);
                $table->string('status', 20)->default('draft'); // draft, approved, partial, paid, void
                $table->unsignedBigInteger('journal_id')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'bill_number'], 'fin_bill_num_unique');
                $table->index(['tenant_id', 'due_date']);
            });
        }

        if (! Schema::hasTable('finance_bill_lines')) {
            Schema::create('finance_bill_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bill_id')->constrained('finance_bills')->cascadeOnDelete();
                $table->string('description', 300);
                $table->decimal('quantity', 12, 2)->default(1);
                $table->decimal('unit_price', 14, 2)->default(0);
                $table->decimal('line_total', 14, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('finance_bank_statement_lines')) {
            Schema::create('finance_bank_statement_lines', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('bank_account_id')->index();
                $table->date('transaction_date');
                $table->string('reference', 150)->nullable();
                $table->string('description', 400);
                $table->decimal('amount', 14, 2); // positive = inflow, negative = outflow
                $table->string('status', 20)->default('unmatched'); // unmatched, matched, excluded
                $table->unsignedBigInteger('matched_journal_id')->nullable();
                $table->timestamp('matched_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('finance_budgets')) {
            Schema::create('finance_budgets', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->foreignId('account_id')->constrained('finance_accounts')->cascadeOnDelete();
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->unsignedSmallInteger('year');
                $table->unsignedTinyInteger('month')->nullable(); // null = annual
                $table->decimal('budget_amount', 14, 2);
                $table->string('notes', 300)->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'year']);
            });
        }

        if (! Schema::hasTable('finance_fixed_assets')) {
            Schema::create('finance_fixed_assets', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('asset_code', 50);
                $table->string('name', 180);
                $table->string('category', 80)->default('equipment');
                $table->date('acquisition_date');
                $table->decimal('purchase_cost', 14, 2);
                $table->decimal('salvage_value', 14, 2)->default(0);
                $table->unsignedSmallInteger('useful_life_months')->default(36);
                $table->decimal('accumulated_depreciation', 14, 2)->default(0);
                $table->string('status', 20)->default('active'); // active, disposed, fully_depreciated
                $table->string('last_depreciated_period', 10)->nullable(); // YYYY-MM
                $table->timestamps();
                $table->unique(['tenant_id', 'asset_code'], 'fin_asset_code_unique');
            });
        }

        if (! Schema::hasTable('finance_cost_allocations')) {
            Schema::create('finance_cost_allocations', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('source_module', 40); // subscription, meetings, other
                $table->string('reference', 120)->nullable();
                $table->string('description', 300);
                $table->string('department_name', 120)->default('General');
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->decimal('amount', 14, 2);
                $table->string('currency', 10)->default('USD');
                $table->date('incurred_date');
                $table->unsignedBigInteger('journal_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('finance_approvals')) {
            Schema::create('finance_approvals', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('entity_type', 40); // journal, bill, period_unlock
                $table->unsignedBigInteger('entity_id');
                $table->decimal('amount', 14, 2)->default(0);
                $table->string('reason', 400)->nullable();
                $table->string('status', 20)->default('pending'); // pending, approved, rejected
                $table->unsignedBigInteger('requested_by');
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_notes', 400)->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'status']);
            });
        }

        if (! Schema::hasTable('finance_audit_logs')) {
            Schema::create('finance_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name', 120)->nullable();
                $table->string('action', 100);
                $table->string('entity_type', 60)->nullable();
                $table->string('entity_id', 80)->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_audit_logs');
        Schema::dropIfExists('finance_approvals');
        Schema::dropIfExists('finance_cost_allocations');
        Schema::dropIfExists('finance_fixed_assets');
        Schema::dropIfExists('finance_budgets');
        Schema::dropIfExists('finance_bank_statement_lines');
        Schema::dropIfExists('finance_bill_lines');
        Schema::dropIfExists('finance_bills');
        Schema::dropIfExists('finance_invoice_lines');
        Schema::dropIfExists('finance_invoices');
        Schema::dropIfExists('finance_journal_lines');
        Schema::dropIfExists('finance_journals');
        Schema::dropIfExists('finance_accounts');
        Schema::dropIfExists('finance_periods');
        Schema::dropIfExists('finance_settings');
    }
};
