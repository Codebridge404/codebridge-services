<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-19
 * Task: POS-Enterprise-Suite (BE #26–#33, #37–#42) - POS Enterprise Tables Migration
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('registers') && ! Schema::hasColumn('registers', 'tenant_id')) {
            Schema::table('registers', function (Blueprint $table) {
                $table->unsignedBigInteger('tenant_id')->nullable()->after('id')->index('registers_tenant_id_idx');
            });
        }

        if (! Schema::hasTable('pos_tips')) {
            Schema::create('pos_tips', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_tips_tenant_idx');
                $table->unsignedBigInteger('sale_id')->nullable()->index('pos_tips_sale_idx');
                $table->unsignedBigInteger('shift_id')->nullable()->index('pos_tips_shift_idx');
                $table->unsignedBigInteger('outlet_id')->nullable()->index('pos_tips_outlet_idx');
                $table->unsignedBigInteger('waitstaff_id')->nullable()->index('pos_tips_staff_idx');
                $table->string('waitstaff_name', 120)->nullable();
                $table->decimal('tip_amount', 12, 2)->default(0);
                $table->decimal('service_charge', 12, 2)->default(0);
                $table->string('currency', 10)->default('USD');
                $table->string('payment_method', 30)->default('card');
                $table->longText('signature_data')->nullable();
                $table->string('notes', 300)->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'shift_id'], 'pos_tips_tenant_shift_idx');
                $table->index(['tenant_id', 'created_at'], 'pos_tips_tenant_created_idx');
            });
        }

        if (! Schema::hasTable('pos_table_reservations')) {
            Schema::create('pos_table_reservations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_res_tenant_idx');
                $table->unsignedBigInteger('outlet_id')->nullable()->index('pos_res_outlet_idx');
                $table->unsignedBigInteger('table_id')->nullable()->index('pos_res_table_idx');
                $table->string('table_name', 80)->nullable();
                $table->string('zone', 80)->default('Main Floor');
                $table->string('guest_name', 160);
                $table->string('guest_phone', 50)->nullable();
                $table->unsignedSmallInteger('party_size')->default(2);
                $table->dateTime('reserved_for')->index('pos_res_date_idx');
                $table->unsignedSmallInteger('duration_minutes')->default(90);
                $table->decimal('deposit_amount', 12, 2)->default(0);
                $table->string('deposit_status', 20)->default('none');
                $table->boolean('is_vip')->default(false);
                $table->string('vip_tag', 60)->nullable();
                $table->string('status', 30)->default('confirmed');
                $table->string('notes', 500)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'reserved_for'], 'pos_res_tenant_date_idx');
                $table->index(['tenant_id', 'status'], 'pos_res_tenant_status_idx');
            });
        }

        if (! Schema::hasTable('pos_kds_station_routes')) {
            Schema::create('pos_kds_station_routes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_kds_rt_tenant_idx');
                $table->unsignedBigInteger('outlet_id')->nullable()->index('pos_kds_rt_outlet_idx');
                $table->unsignedBigInteger('category_id')->nullable()->index('pos_kds_rt_cat_idx');
                $table->unsignedBigInteger('product_id')->nullable()->index('pos_kds_rt_prod_idx');
                $table->string('station_name', 60);
                $table->string('printer_ip', 64)->nullable();
                $table->unsignedInteger('printer_port')->nullable()->default(9100);
                $table->unsignedSmallInteger('priority')->default(10);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->index(['tenant_id', 'category_id'], 'pos_kds_route_cat_idx');
                $table->index(['tenant_id', 'product_id'], 'pos_kds_route_prod_idx');
            });
        }

        if (! Schema::hasTable('pos_promotions')) {
            Schema::create('pos_promotions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_promo_tenant_idx');
                $table->string('name', 160);
                $table->string('description', 400)->nullable();
                $table->string('promo_type', 30)->default('percentage');
                $table->decimal('discount_value', 12, 2)->default(0);
                $table->decimal('min_spend', 12, 2)->default(0);
                $table->decimal('max_discount', 12, 2)->nullable();
                $table->json('days_of_week')->nullable();
                $table->string('start_time', 8)->nullable();
                $table->string('end_time', 8)->nullable();
                $table->date('starts_at')->nullable();
                $table->date('ends_at')->nullable();
                $table->unsignedBigInteger('category_id')->nullable();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->unsignedSmallInteger('priority')->default(10);
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'is_active'], 'pos_promo_tenant_active_idx');
            });
        }

        if (! Schema::hasTable('pos_gift_cards')) {
            Schema::create('pos_gift_cards', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_gc_tenant_idx');
                $table->string('code', 64);
                $table->string('pin_hash', 255);
                $table->string('type', 20)->default('gift_card');
                $table->decimal('initial_balance', 12, 2)->default(0);
                $table->decimal('current_balance', 12, 2)->default(0);
                $table->string('currency', 10)->default('USD');
                $table->unsignedBigInteger('customer_id')->nullable()->index('pos_gc_customer_idx');
                $table->string('status', 20)->default('active');
                $table->date('expires_at')->nullable();
                $table->unsignedBigInteger('issued_by')->nullable();
                $table->string('notes', 300)->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'code'], 'pos_gc_tenant_code_uq');
            });
        }

        if (! Schema::hasTable('pos_gift_card_transactions')) {
            Schema::create('pos_gift_card_transactions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_gct_tenant_idx');
                $table->foreignId('gift_card_id')->constrained('pos_gift_cards')->cascadeOnDelete();
                $table->string('type', 20);
                $table->decimal('amount', 12, 2);
                $table->decimal('balance_before', 12, 2);
                $table->decimal('balance_after', 12, 2);
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->string('reference', 100)->nullable();
                $table->string('notes', 300)->nullable();
                $table->unsignedBigInteger('performed_by')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'gift_card_id'], 'pos_gct_tenant_card_idx');
            });
        }

        if (! Schema::hasTable('pos_printers')) {
            Schema::create('pos_printers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_pr_tenant_idx');
                $table->unsignedBigInteger('outlet_id')->nullable()->index('pos_pr_outlet_idx');
                $table->unsignedBigInteger('register_id')->nullable()->index('pos_pr_register_idx');
                $table->string('name', 120);
                $table->string('role', 40)->default('receipt');
                $table->string('connection_type', 30)->default('network');
                $table->string('ip_address', 64)->nullable();
                $table->unsignedInteger('port')->nullable()->default(9100);
                $table->string('paper_width', 16)->default('80mm');
                $table->string('station_name', 60)->nullable();
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_ping_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_print_jobs')) {
            Schema::create('pos_print_jobs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_pj_tenant_idx');
                $table->unsignedBigInteger('printer_id')->nullable()->index('pos_pj_printer_idx');
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->string('job_type', 40);
                $table->string('reference_type', 40)->nullable();
                $table->string('reference_id', 80)->nullable();
                $table->json('payload')->nullable();
                $table->unsignedTinyInteger('copies')->default(1);
                $table->string('status', 20)->default('queued');
                $table->string('error_message', 400)->nullable();
                $table->unsignedBigInteger('queued_by')->nullable();
                $table->timestamp('printed_at')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'status'], 'pos_pj_tenant_status_idx');
            });
        }

        if (! Schema::hasTable('pos_supervisor_overrides')) {
            Schema::create('pos_supervisor_overrides', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_ov_tenant_idx');
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->unsignedBigInteger('supervisor_user_id')->nullable()->index('pos_ov_sup_idx');
                $table->string('supervisor_name', 120)->nullable();
                $table->unsignedBigInteger('requested_by_user_id')->nullable();
                $table->string('action', 60);
                $table->string('target_type', 60)->nullable();
                $table->string('target_id', 80)->nullable();
                $table->string('reason', 400);
                $table->json('metadata')->nullable();
                $table->boolean('approved')->default(true);
                $table->string('ip_address', 64)->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'action'], 'pos_ov_tenant_action_idx');
            });
        }

        if (! Schema::hasTable('pos_loyalty_settings')) {
            Schema::create('pos_loyalty_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->unique('pos_loy_set_tenant_uq');
                $table->decimal('points_per_dollar', 10, 4)->default(1.0000);
                $table->decimal('dollar_per_point', 10, 4)->default(0.0100);
                $table->unsignedInteger('silver_threshold')->default(0);
                $table->unsignedInteger('gold_threshold')->default(500);
                $table->unsignedInteger('platinum_threshold')->default(2000);
                $table->unsignedInteger('min_redeem_points')->default(10);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_loyalty_transactions')) {
            Schema::create('pos_loyalty_transactions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_loy_tx_tenant_idx');
                $table->unsignedBigInteger('customer_id')->index('pos_loy_tx_cust_idx');
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->string('type', 20);
                $table->integer('points');
                $table->integer('balance_after');
                $table->decimal('cash_value', 12, 2)->default(0);
                $table->string('notes', 300)->nullable();
                $table->unsignedBigInteger('performed_by')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'customer_id'], 'pos_loy_tx_tenant_cust_idx');
            });
        }

        if (! Schema::hasTable('pos_product_modifiers')) {
            Schema::create('pos_product_modifiers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_mod_tenant_idx');
                $table->unsignedBigInteger('product_id')->index('pos_mod_prod_idx');
                $table->string('group_name', 80);
                $table->string('option_name', 120);
                $table->decimal('price_delta', 12, 2)->default(0);
                $table->unsignedBigInteger('component_product_id')->nullable()->index('pos_mod_comp_idx');
                $table->decimal('component_qty', 12, 4)->default(0);
                $table->string('selection_type', 20)->default('single');
                $table->boolean('is_required')->default(false);
                $table->boolean('is_default')->default(false);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->index(['tenant_id', 'product_id'], 'pos_mod_tenant_prod_idx');
            });
        }

        if (! Schema::hasTable('pos_shift_links')) {
            Schema::create('pos_shift_links', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('pos_sl_tenant_idx');
                $table->unsignedBigInteger('shift_id');
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->unsignedBigInteger('employee_user_id')->nullable();
                $table->decimal('total_sales', 14, 2)->default(0);
                $table->decimal('total_tips', 14, 2)->default(0);
                $table->decimal('total_tax', 14, 2)->default(0);
                $table->decimal('commission_rate', 6, 2)->default(0);
                $table->decimal('commission_amount', 14, 2)->default(0);
                $table->unsignedBigInteger('gl_journal_id')->nullable();
                $table->string('gl_status', 30)->default('pending');
                $table->string('hrm_status', 30)->default('synced');
                $table->timestamp('synced_at')->nullable();
                $table->unsignedBigInteger('synced_by')->nullable();
                $table->string('notes', 300)->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'shift_id'], 'pos_shift_link_tenant_shift_uq');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_shift_links');
        Schema::dropIfExists('pos_product_modifiers');
        Schema::dropIfExists('pos_loyalty_transactions');
        Schema::dropIfExists('pos_loyalty_settings');
        Schema::dropIfExists('pos_supervisor_overrides');
        Schema::dropIfExists('pos_print_jobs');
        Schema::dropIfExists('pos_printers');
        Schema::dropIfExists('pos_gift_card_transactions');
        Schema::dropIfExists('pos_gift_cards');
        Schema::dropIfExists('pos_promotions');
        Schema::dropIfExists('pos_kds_station_routes');
        Schema::dropIfExists('pos_table_reservations');
        Schema::dropIfExists('pos_tips');
    }
};
