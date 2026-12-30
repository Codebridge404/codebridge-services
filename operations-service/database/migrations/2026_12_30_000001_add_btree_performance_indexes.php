<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Composite B-Tree indexes for high-traffic operations-service queries
     * (POS sales, sale lines, shifts, payments, reconciliation, inventory, and finance).
     *
     * Format: [table => [index_name => [col1, col2, ...]]]
     */
    private const BTREE_INDEXES = [
        'sales' => [
            'idx_btree_sales_tenant_outlet_created' => ['tenant_id', 'outlet_id', 'created_at'],
        ],
        'sale_lines' => [
            'idx_btree_sale_lines_tenant_sale' => ['tenant_id', 'sale_id'],
            'idx_btree_sale_lines_tenant_product' => ['tenant_id', 'product_id'],
        ],
        'payments' => [
            'idx_btree_payments_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'payment_attempts' => [
            'idx_btree_pay_attempts_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'refunds' => [
            'idx_btree_refunds_tenant_created' => ['tenant_id', 'created_at'],
        ],
        'refund_lines' => [
            'idx_btree_refund_lines_tenant_product' => ['tenant_id', 'product_id'],
        ],
        'shifts' => [
            'idx_btree_shifts_tenant_outlet_status' => ['tenant_id', 'outlet_id', 'status'],
        ],
        'registers' => [
            'idx_btree_registers_tenant_outlet_active' => ['tenant_id', 'outlet_id', 'is_active'],
        ],
        'warehouses' => [
            'idx_btree_warehouses_tenant_active' => ['tenant_id', 'is_active'],
        ],
        'product_variants' => [
            'idx_btree_prod_variants_product_active' => ['product_id', 'is_active'],
        ],
        'pos_promotions' => [
            'idx_btree_pos_promos_tenant_priority' => ['tenant_id', 'priority'],
        ],
        'cart_holds' => [
            'idx_btree_cart_holds_tenant_status_exp' => ['tenant_id', 'status', 'expires_at'],
        ],
        'reconciliations' => [
            'idx_btree_reconciliations_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'reconciliation_exceptions' => [
            'idx_btree_recon_exc_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'stock_reservations' => [
            'idx_btree_stock_res_tenant_status_exp' => ['tenant_id', 'status', 'expires_at'],
            'idx_btree_stock_res_wh_prod_status' => ['warehouse_id', 'product_id', 'status'],
        ],
        'stock_transfers' => [
            'idx_btree_stock_transfers_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'purchase_orders' => [
            'idx_btree_po_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'purchases' => [
            'idx_btree_purchases_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'finance_invoices' => [
            'idx_btree_fin_invoices_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'finance_bills' => [
            'idx_btree_fin_bills_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'expenses' => [
            'idx_btree_expenses_tenant_created' => ['tenant_id', 'created_at'],
        ],
        'cash_drawer_movements' => [
            'idx_btree_cash_drawer_tenant_created' => ['tenant_id', 'created_at'],
        ],
        'coupons' => [
            'idx_btree_coupons_tenant_active_exp' => ['tenant_id', 'is_active', 'expires_at'],
        ],
        'discounts' => [
            'idx_btree_discounts_tenant_status' => ['tenant_id', 'status'],
        ],
        'brands' => [
            'idx_btree_brands_tenant_active' => ['tenant_id', 'is_active'],
        ],
        'customers' => [
            'idx_btree_ops_customers_tenant_active_created' => ['tenant_id', 'is_active', 'created_at'],
        ],
        'suppliers' => [
            'idx_btree_ops_suppliers_tenant_active' => ['tenant_id', 'is_active'],
        ],
        'restaurant_tables' => [
            'idx_btree_tables_tenant_status' => ['tenant_id', 'status'],
        ],
        'api_request_logs' => [
            'idx_btree_ops_api_req_logs_tenant_created' => ['tenant_id', 'created_at'],
        ],
        'audit_logs' => [
            'idx_btree_ops_audit_logs_outlet_created' => ['outlet_id', 'created_at'],
        ],
    ];

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        $algorithm = $driver === 'sqlite' ? null : 'btree';

        foreach (self::BTREE_INDEXES as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $existingIndexNames = $this->getExistingIndexNames($tableName);

            foreach ($indexes as $indexName => $columns) {
                if (in_array($indexName, $existingIndexNames, true)) {
                    continue;
                }

                if (! Schema::hasColumns($tableName, $columns)) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName, $algorithm): void {
                    $table->index($columns, $indexName, $algorithm);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::BTREE_INDEXES as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $existingIndexNames = $this->getExistingIndexNames($tableName);

            foreach (array_keys($indexes) as $indexName) {
                if (! in_array($indexName, $existingIndexNames, true)) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
                    $table->dropIndex($indexName);
                });
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function getExistingIndexNames(string $tableName): array
    {
        return array_values(array_filter(array_map(
            static fn (array $index): ?string => $index['name'] ?? null,
            Schema::getIndexes($tableName)
        )));
    }
};
