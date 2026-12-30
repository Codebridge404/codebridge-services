<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BTreePerformanceIndexesTest extends TestCase
{
    use RefreshDatabase;

    public function test_core_auth_service_tables_have_btree_performance_indexes(): void
    {
        $expectedIndexes = [
            'tenants' => ['idx_btree_tenants_status_created'],
            'users' => ['idx_btree_users_active_created'],
            'tenant_users' => ['idx_btree_tenant_users_tenant_status'],
            'tenant_modules' => ['idx_btree_tenant_modules_tenant_active'],
            'subscription_plans' => ['idx_btree_sub_plans_type_active'],
            'tenant_subscriptions' => [
                'idx_btree_tenant_subs_tenant_status_exp',
                'idx_btree_tenant_subs_status_exp',
            ],
            'subscription_payments' => [
                'idx_btree_sub_payments_status_exp',
                'idx_btree_sub_payments_status_created',
            ],
            'audit_logs' => [
                'idx_btree_audit_logs_tenant_created',
                'idx_btree_audit_logs_user_created',
            ],
            'api_request_logs' => [
                'idx_btree_api_req_logs_tenant_created',
                'idx_btree_api_req_logs_created',
            ],
            'meetings' => [
                'idx_btree_meetings_tenant_status_start',
                'idx_btree_meetings_tenant_start_end',
            ],
            'outlets' => ['idx_btree_outlets_tenant_active'],
            'customers' => [
                'idx_btree_customers_tenant_active_created',
                'idx_btree_customers_tenant_email',
            ],
            'employees' => [
                'idx_btree_employees_tenant_status',
                'idx_btree_employees_tenant_active',
            ],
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
