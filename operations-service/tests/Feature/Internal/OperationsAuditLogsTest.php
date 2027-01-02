<?php

namespace Tests\Feature\Internal;

use App\Services\OperationsAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OperationsAuditLogsTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'test_internal_audit_token_2027';

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('services.auth.internal_token', $this->token);
    }

    public function test_internal_audit_logs_requires_valid_service_token(): void
    {
        $this->getJson('/api/v1/internal/audit-logs')->assertStatus(401);

        $this->withHeaders(['X-Internal-Service-Token' => 'invalid-token'])
            ->getJson('/api/v1/internal/audit-logs')
            ->assertStatus(401);
    }

    public function test_operations_audit_service_records_redacted_entries_and_internal_endpoint_aggregates_and_filters(): void
    {
        $request = Request::create('/api/v1/products/42/status', 'PATCH', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.55',
        ]);
        $request->setUserResolver(static fn () => (object) [
            'id' => 7,
            'name' => 'Sok Manager',
            'tenant_id' => 14,
        ]);

        OperationsAuditService::record(
            request: $request,
            action: 'catalog.product.status_updated',
            module: 'catalog',
            auditableType: 'product',
            auditableId: 42,
            oldValues: ['is_active' => true],
            newValues: ['is_active' => false, 'api_key' => 'super-secret-value'],
            tenantId: 14,
            outletId: 3
        );

        DB::table('inventory_master_audit_logs')->insert([
            'tenant_id' => 14,
            'user_id' => 8,
            'user_name' => 'Warehouse Staff',
            'ip_address' => '198.51.100.56',
            'entity_type' => 'warehouse',
            'entity_id' => '99',
            'action' => 'inventory.warehouse.updated',
            'changes' => json_encode(['status' => 'active']),
            'created_at' => now()->addSecond(),
            'updated_at' => now()->addSecond(),
        ]);

        DB::table('finance_audit_logs')->insert([
            'tenant_id' => 99,
            'user_id' => 12,
            'user_name' => 'Other Org Finance',
            'action' => 'finance.journal.posted',
            'entity_type' => 'journal',
            'entity_id' => '501',
            'payload' => json_encode(['amount' => 120.50]),
            'created_at' => now()->addSeconds(2),
            'updated_at' => now()->addSeconds(2),
        ]);

        // Unfiltered Super Admin query returns all 3 entries sorted newest first
        $response = $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->getJson('/api/v1/internal/audit-logs?limit=20')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(3, 'data');

        $this->assertSame('finance.journal.posted', $response->json('data.0.action'));
        $this->assertSame('inventory.warehouse.updated', $response->json('data.1.action'));
        $this->assertSame('catalog.product.status_updated', $response->json('data.2.action'));
        $this->assertSame('********', $response->json('data.2.payload.new_values.api_key'));

        // Tenant filter strictly isolates tenant 14 (excludes tenant 99)
        $tenantResponse = $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->getJson('/api/v1/internal/audit-logs?tenant_id=14')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        foreach ($tenantResponse->json('data') as $entry) {
            $this->assertSame(14, $entry['tenant_id']);
        }

        // Module filter narrows to catalog only
        $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->getJson('/api/v1/internal/audit-logs?tenant_id=14&module=catalog')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action', 'catalog.product.status_updated')
            ->assertJsonPath('data.0.user_name', 'Sok Manager');
    }
}
