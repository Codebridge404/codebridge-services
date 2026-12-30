<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BTreePerformanceIndexesTest extends TestCase
{
    use RefreshDatabase;

    public function test_core_operations_service_tables_have_btree_performance_indexes(): void
    {
        $expectedIndexes = [
            'sales' => ['idx_btree_sales_tenant_outlet_created'],
            'sale_lines' => [
                'idx_btree_sale_lines_tenant_sale',
                'idx_btree_sale_lines_tenant_product',
            ],
            'payments' => ['idx_btree_payments_tenant_status_created'],
            'payment_attempts' => ['idx_btree_pay_attempts_tenant_status_created'],
            'shifts' => ['idx_btree_shifts_tenant_outlet_status'],
            'registers' => ['idx_btree_registers_tenant_outlet_active'],
            'warehouses' => ['idx_btree_warehouses_tenant_active'],
            'pos_promotions' => ['idx_btree_pos_promos_tenant_priority'],
            'reconciliation_exceptions' => ['idx_btree_recon_exc_tenant_status_created'],
            'stock_reservations' => [
                'idx_btree_stock_res_tenant_status_exp',
                'idx_btree_stock_res_wh_prod_status',
            ],
            'finance_invoices' => ['idx_btree_fin_invoices_tenant_status_created'],
        ];

        foreach ($expectedIndexes as $table => $indexNames) {
            $this->assertTrue(Schema::hasTable($table), "Expected table [{$table}] to exist.");
            $actual = array_column(Schema::getIndexes($table), 'name');

            foreach ($indexNames as $indexName) {
                $this->assertContains(
                    $indexName,
                    $actual,
                    "Expected B-Tree index [{$indexName}] to exist on table [{$table}]."
                );
            }
        }
    }
}
