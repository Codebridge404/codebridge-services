<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Composite B-Tree indexes for high-traffic auth-service queries
     * (tenant isolation, subscription billing, RBAC, audit logs, CRM, HRM, and MMS).
     *
     * Format: [table => [index_name => [col1, col2, ...]]]
     */
    private const BTREE_INDEXES = [
        'tenants' => [
            'idx_btree_tenants_status_created' => ['status', 'created_at'],
        ],
        'users' => [
            'idx_btree_users_active_created' => ['is_active', 'created_at'],
        ],
        'tenant_users' => [
            'idx_btree_tenant_users_tenant_status' => ['tenant_id', 'status'],
        ],
        'tenant_modules' => [
            'idx_btree_tenant_modules_tenant_active' => ['tenant_id', 'is_active'],
        ],
        'subscription_plans' => [
            'idx_btree_sub_plans_type_active' => ['plan_type', 'is_active'],
        ],
        'tenant_subscriptions' => [
            'idx_btree_tenant_subs_tenant_status_exp' => ['tenant_id', 'status', 'expires_at'],
            'idx_btree_tenant_subs_status_exp' => ['status', 'expires_at'],
        ],
        'subscription_payments' => [
            'idx_btree_sub_payments_status_exp' => ['status', 'expires_at'],
            'idx_btree_sub_payments_status_created' => ['status', 'created_at'],
        ],
        'refresh_tokens' => [
            'idx_btree_refresh_tokens_revoked_exp' => ['revoked_at', 'expires_at'],
        ],
        'audit_logs' => [
            'idx_btree_audit_logs_tenant_created' => ['tenant_id', 'created_at'],
            'idx_btree_audit_logs_user_created' => ['user_id', 'created_at'],
        ],
        'api_request_logs' => [
            'idx_btree_api_req_logs_tenant_created' => ['tenant_id', 'created_at'],
            'idx_btree_api_req_logs_created' => ['created_at'],
        ],
        'api_keys' => [
            'idx_btree_api_keys_tenant_active_exp' => ['tenant_id', 'is_active', 'expires_at'],
        ],
        'outlets' => [
            'idx_btree_outlets_tenant_active' => ['tenant_id', 'is_active'],
        ],
        'meetings' => [
            'idx_btree_meetings_tenant_status_start' => ['tenant_id', 'status', 'start_time'],
            'idx_btree_meetings_tenant_start_end' => ['tenant_id', 'start_time', 'end_time'],
        ],
        'customers' => [
            'idx_btree_customers_tenant_active_created' => ['tenant_id', 'is_active', 'created_at'],
            'idx_btree_customers_tenant_email' => ['tenant_id', 'email'],
        ],
        'leads' => [
            'idx_btree_leads_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'deals' => [
            'idx_btree_deals_tenant_created' => ['tenant_id', 'created_at'],
        ],
        'crm_activities' => [
            'idx_btree_crm_activities_tenant_created' => ['tenant_id', 'created_at'],
        ],
        'employees' => [
            'idx_btree_employees_tenant_status' => ['tenant_id', 'status'],
            'idx_btree_employees_tenant_active' => ['tenant_id', 'is_active'],
        ],
        'attendances' => [
            'idx_btree_attendances_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'support_tickets' => [
            'idx_btree_support_tickets_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'tenant_billing_invoices' => [
            'idx_btree_tbi_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'tenant_data_exports' => [
            'idx_btree_tde_tenant_status_created' => ['tenant_id', 'status', 'created_at'],
        ],
        'digital_vouchers' => [
            'idx_btree_vouchers_tenant_status_exp' => ['tenant_id', 'status', 'expires_at'],
        ],
        'gift_cards' => [
            'idx_btree_gift_cards_tenant_active_exp' => ['tenant_id', 'is_active', 'expires_at'],
        ],
        'store_credit_invoices' => [
            'idx_btree_sc_invoices_tenant_status_exp' => ['tenant_id', 'status', 'expires_at'],
        ],
        'user_invitations' => [
            'idx_btree_user_invites_tenant_email' => ['tenant_id', 'email'],
            'idx_btree_user_invites_tenant_exp' => ['tenant_id', 'expires_at'],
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
