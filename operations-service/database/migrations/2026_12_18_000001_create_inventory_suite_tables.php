<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phases-1-5 - Complete Inventory & Supply Chain Suite Migration
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('inventory_uoms')) {
            Schema::create('inventory_uoms', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('code', 20);
                $table->string('name', 80);
                $table->boolean('is_base')->default(false);
                $table->timestamps();
                $table->unique(['tenant_id', 'code'], 'inv_uom_tenant_code_uq');
            });
        }

        if (! Schema::hasTable('inventory_product_uoms')) {
            Schema::create('inventory_product_uoms', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('product_id');
                $table->foreignId('uom_id')->constrained('inventory_uoms')->cascadeOnDelete();
                $table->decimal('conversion_factor', 14, 4); // e.g., 24 units per case
                $table->boolean('is_default_purchase')->default(false);
                $table->timestamps();
                $table->unique(['tenant_id', 'product_id', 'uom_id'], 'inv_prod_uom_uq');
            });
        }

        if (! Schema::hasTable('inventory_barcodes')) {
            Schema::create('inventory_barcodes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->string('format', 20); // EAN13, CODE128, QR
                $table->string('code', 120);
                $table->string('label', 160)->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'code'], 'inv_barcode_tenant_code_uq');
            });
        }

        if (! Schema::hasTable('inventory_locations')) {
            Schema::create('inventory_locations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('warehouse_id')->index();
                $table->string('zone', 30);
                $table->string('aisle', 30);
                $table->string('rack', 30);
                $table->string('bin', 30);
                $table->string('code', 80);
                $table->unsignedInteger('capacity')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['tenant_id', 'warehouse_id', 'code'], 'inv_loc_wh_code_uq');
            });
        }

        if (! Schema::hasTable('inventory_batches')) {
            Schema::create('inventory_batches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('warehouse_id')->nullable()->index();
                $table->unsignedBigInteger('location_id')->nullable();
                $table->string('lot_number', 80);
                $table->date('manufactured_date')->nullable();
                $table->date('expiry_date')->nullable()->index();
                $table->string('supplier_ref', 120)->nullable();
                $table->decimal('quantity', 14, 4)->default(0);
                $table->decimal('unit_cost', 14, 4)->default(0);
                $table->boolean('is_quarantined')->default(false);
                $table->timestamps();
                $table->unique(['tenant_id', 'product_id', 'lot_number'], 'inv_batch_lot_uq');
            });
        }

        if (! Schema::hasTable('inventory_serial_numbers')) {
            Schema::create('inventory_serial_numbers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->unsignedBigInteger('batch_id')->nullable();
                $table->string('serial_number', 120);
                $table->string('status', 30)->default('in_stock'); // in_stock, reserved, sold, returned, warranty, scrapped
                $table->date('warranty_expires_at')->nullable();
                $table->string('notes', 300)->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'serial_number'], 'inv_serial_tenant_uq');
            });
        }

        if (! Schema::hasTable('inventory_stocktake_sessions')) {
            Schema::create('inventory_stocktake_sessions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('outlet_id')->index();
                $table->string('reference', 60);
                $table->boolean('is_blind')->default(true);
                $table->string('status', 30)->default('open'); // open, submitted, pending_approval, completed, cancelled
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'reference'], 'inv_st_ref_uq');
            });
        }

        if (! Schema::hasTable('inventory_stocktake_lines')) {
            Schema::create('inventory_stocktake_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->foreignId('session_id')->constrained('inventory_stocktake_sessions')->cascadeOnDelete();
                $table->unsignedBigInteger('product_id');
                $table->decimal('expected_qty', 14, 4)->default(0);
                $table->decimal('counted_qty', 14, 4)->nullable();
                $table->decimal('variance_qty', 14, 4)->default(0);
                $table->decimal('unit_cost', 14, 4)->default(0);
                $table->decimal('variance_value', 14, 2)->default(0);
                $table->timestamps();
                $table->unique(['session_id', 'product_id'], 'inv_st_line_uq');
            });
        }

        if (! Schema::hasTable('inventory_discrepancy_approvals')) {
            Schema::create('inventory_discrepancy_approvals', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->foreignId('session_id')->constrained('inventory_stocktake_sessions')->cascadeOnDelete();
                $table->decimal('total_variance_value', 14, 2)->default(0);
                $table->string('status', 20)->default('pending'); // pending, approved, rejected
                $table->unsignedBigInteger('requested_by');
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('notes', 400)->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'status']);
            });
        }

        if (! Schema::hasTable('inventory_three_way_matches')) {
            Schema::create('inventory_three_way_matches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('purchase_order_id')->index();
                $table->unsignedBigInteger('bill_id')->nullable();
                $table->decimal('po_amount', 14, 2);
                $table->decimal('grn_qty', 14, 4);
                $table->decimal('po_qty', 14, 4);
                $table->decimal('invoice_amount', 14, 2);
                $table->decimal('tolerance_pct', 5, 2)->default(2.00);
                $table->decimal('variance_amount', 14, 2)->default(0);
                $table->string('status', 20)->default('matched'); // matched, variance, rejected
                $table->unsignedBigInteger('checked_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('inventory_boms')) {
            Schema::create('inventory_boms', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('product_id'); // finished kit
                $table->string('name', 160);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['tenant_id', 'product_id'], 'inv_bom_prod_uq');
            });
        }

        if (! Schema::hasTable('inventory_bom_items')) {
            Schema::create('inventory_bom_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->foreignId('bom_id')->constrained('inventory_boms')->cascadeOnDelete();
                $table->unsignedBigInteger('component_product_id');
                $table->decimal('quantity_required', 14, 4);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('inventory_landed_costs')) {
            Schema::create('inventory_landed_costs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('purchase_order_id')->index();
                $table->decimal('freight_amount', 14, 2)->default(0);
                $table->decimal('customs_amount', 14, 2)->default(0);
                $table->decimal('shipping_amount', 14, 2)->default(0);
                $table->decimal('other_amount', 14, 2)->default(0);
                $table->decimal('total_landed_cost', 14, 2)->default(0);
                $table->string('allocation_method', 20)->default('value'); // value, quantity
                $table->string('notes', 300)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('inventory_picking_waves')) {
            Schema::create('inventory_picking_waves', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('warehouse_id')->index();
                $table->string('wave_number', 60);
                $table->string('wave_type', 20)->default('pick'); // pick, put_away
                $table->string('status', 20)->default('open'); // open, in_progress, completed, cancelled
                $table->unsignedBigInteger('assigned_to')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'wave_number'], 'inv_wave_num_uq');
            });
        }

        if (! Schema::hasTable('inventory_picking_wave_items')) {
            Schema::create('inventory_picking_wave_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->foreignId('wave_id')->constrained('inventory_picking_waves')->cascadeOnDelete();
                $table->unsignedBigInteger('product_id');
                $table->unsignedBigInteger('location_id')->nullable();
                $table->decimal('target_qty', 14, 4);
                $table->decimal('completed_qty', 14, 4)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('inventory_qc_inspections')) {
            Schema::create('inventory_qc_inspections', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->unsignedBigInteger('batch_id')->nullable();
                $table->unsignedBigInteger('purchase_order_id')->nullable();
                $table->decimal('quantity', 14, 4);
                $table->unsignedInteger('sample_size')->default(1);
                $table->unsignedInteger('defect_count')->default(0);
                $table->string('status', 20)->default('pending_qc'); // pending_qc, passed, quarantined
                $table->string('notes', 400)->nullable();
                $table->unsignedBigInteger('inspected_by')->nullable();
                $table->timestamp('inspected_at')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'status']);
            });
        }

        if (! Schema::hasTable('inventory_par_levels')) {
            Schema::create('inventory_par_levels', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('outlet_id');
                $table->unsignedBigInteger('product_id');
                $table->decimal('min_qty', 14, 4)->default(0);
                $table->decimal('max_qty', 14, 4)->default(0);
                $table->timestamps();
                $table->unique(['tenant_id', 'outlet_id', 'product_id'], 'inv_par_uq');
            });
        }

        if (! Schema::hasTable('inventory_offline_sync_logs')) {
            Schema::create('inventory_offline_sync_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('idempotency_key', 120);
                $table->string('action', 40); // scan, count, adjust
                $table->json('payload');
                $table->string('status', 20)->default('applied'); // applied, conflict, duplicate
                $table->string('message', 300)->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'idempotency_key'], 'inv_offline_idem_uq');
            });
        }

        if (! Schema::hasTable('inventory_asns')) {
            Schema::create('inventory_asns', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('purchase_order_id')->index();
                $table->unsignedBigInteger('supplier_id')->nullable();
                $table->string('asn_number', 60);
                $table->string('carrier', 100)->nullable();
                $table->string('tracking_number', 120)->nullable();
                $table->date('expected_arrival')->nullable();
                $table->string('status', 20)->default('acknowledged'); // acknowledged, in_transit, arrived, received
                $table->timestamps();
                $table->unique(['tenant_id', 'asn_number'], 'inv_asn_num_uq');
            });
        }

        if (! Schema::hasTable('inventory_alert_rules')) {
            Schema::create('inventory_alert_rules', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->unique();
                $table->string('telegram_chat_id', 80)->nullable();
                $table->string('alert_email', 180)->nullable();
                $table->unsignedInteger('low_stock_threshold')->default(10);
                $table->unsignedInteger('expiry_warning_days')->default(14);
                $table->boolean('is_enabled')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('inventory_rtvs')) {
            Schema::create('inventory_rtvs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('supplier_id')->nullable();
                $table->string('supplier_name', 180);
                $table->unsignedBigInteger('purchase_order_id')->nullable();
                $table->string('rtv_number', 60);
                $table->string('reason', 300);
                $table->decimal('total_amount', 14, 2)->default(0);
                $table->string('status', 20)->default('draft'); // draft, shipped, credited, closed
                $table->timestamps();
                $table->unique(['tenant_id', 'rtv_number'], 'inv_rtv_num_uq');
            });
        }

        if (! Schema::hasTable('inventory_channel_buffers')) {
            Schema::create('inventory_channel_buffers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('product_id');
                $table->unsignedTinyInteger('pos_pct')->default(70);
                $table->unsignedTinyInteger('ecommerce_pct')->default(30);
                $table->unsignedInteger('safety_stock_units')->default(0);
                $table->timestamps();
                $table->unique(['tenant_id', 'product_id'], 'inv_buf_prod_uq');
            });
        }

        if (! Schema::hasTable('inventory_master_audit_logs')) {
            Schema::create('inventory_master_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name', 120)->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('entity_type', 60);
                $table->string('entity_id', 80);
                $table->string('action', 80);
                $table->json('changes')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('inventory_consignment_settlements')) {
            Schema::create('inventory_consignment_settlements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('supplier_id')->nullable();
                $table->string('supplier_name', 180);
                $table->string('period', 10); // YYYY-MM
                $table->decimal('units_sold', 14, 4)->default(0);
                $table->decimal('payout_amount', 14, 2)->default(0);
                $table->string('status', 20)->default('draft'); // draft, approved, paid
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('inventory_periods')) {
            Schema::create('inventory_periods', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedSmallInteger('year');
                $table->unsignedTinyInteger('month');
                $table->string('status', 20)->default('open'); // open, closed
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'year', 'month'], 'inv_period_uq');
            });
        }

        if (! Schema::hasTable('inventory_catalog_pushes')) {
            Schema::create('inventory_catalog_pushes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('product_id');
                $table->json('outlet_ids');
                $table->decimal('price_override', 14, 2)->nullable();
                $table->decimal('cost_override', 14, 4)->nullable();
                $table->string('status', 20)->default('pushed'); // pushed, rolled_back
                $table->unsignedBigInteger('pushed_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('inventory_webhooks')) {
            Schema::create('inventory_webhooks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('url', 500);
                $table->json('events');
                $table->string('signing_secret', 120);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('inventory_webhook_deliveries')) {
            Schema::create('inventory_webhook_deliveries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->foreignId('webhook_id')->constrained('inventory_webhooks')->cascadeOnDelete();
                $table->string('event', 80);
                $table->json('payload');
                $table->string('signature', 128);
                $table->string('status', 20)->default('queued'); // queued, delivered, failed
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('last_attempt_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        $tables = [
            'inventory_webhook_deliveries',
            'inventory_webhooks',
            'inventory_catalog_pushes',
            'inventory_periods',
            'inventory_consignment_settlements',
            'inventory_master_audit_logs',
            'inventory_channel_buffers',
            'inventory_rtvs',
            'inventory_alert_rules',
            'inventory_asns',
            'inventory_offline_sync_logs',
            'inventory_par_levels',
            'inventory_qc_inspections',
            'inventory_picking_wave_items',
            'inventory_picking_waves',
            'inventory_landed_costs',
            'inventory_bom_items',
            'inventory_boms',
            'inventory_three_way_matches',
            'inventory_discrepancy_approvals',
            'inventory_stocktake_lines',
            'inventory_stocktake_sessions',
            'inventory_serial_numbers',
            'inventory_batches',
            'inventory_locations',
            'inventory_barcodes',
            'inventory_product_uoms',
            'inventory_uoms',
        ];
        foreach ($tables as $t) {
            Schema::dropIfExists($t);
        }
    }
};
