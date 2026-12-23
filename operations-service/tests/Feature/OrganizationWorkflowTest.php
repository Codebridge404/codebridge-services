<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganizationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function actor(int $id, string $role): void
    {
        $user = User::factory()->make(['role' => $role, 'tenant_id' => '10']);
        $user->id = $id;
        Sanctum::actingAs($user, ['*']);
    }

    private function policy(string $domain, string $role, bool $dual = true): void
    {
        config(['services.auth.internal_token' => 'internal-test', 'services.auth.app_key' => 'test-app']);
        Http::preventStrayRequests();
        Http::fake(['*/internal/approval-rule' => function ($request) use ($domain, $role, $dual) {
            $this->assertTrue($request->hasHeader('X-Internal-Service-Token', 'internal-test'));
            $this->assertSame(10, $request['tenant_id']);
            $this->assertSame($domain, $request['domain']);

            return Http::response(['status' => 'success', 'data' => [
                'tenant_id' => 10, 'domain' => $domain,
                'rule' => ['domain' => $domain, 'required_role' => $role, 'require_dual_approval' => $dual],
            ]]);
        }]);
    }

    public function test_expense_requires_two_distinct_approvers_for_the_same_action(): void
    {
        $this->policy('expenses', 'accountant');
        $payload = ['amount' => 500, 'date_paid' => '2026-12-01', 'category' => 'Supplies', 'description' => 'Milk'];
        $path = '/api/v1/expenses';
        $this->actor(11, 'admin');
        $this->postJson($path, $payload)->assertForbidden();
        $this->actor(12, 'accountant');
        $payload['approval_id'] = $this->postJson($path, $payload)->assertStatus(202)->json('data.approval_id');
        $this->postJson($path, $payload)->assertForbidden();
        $this->actor(13, 'accountant');
        $this->postJson($path, ['amount' => 1000] + $payload)->assertConflict();
        $this->assertDatabaseCount('expenses', 0);
        $this->postJson($path, $payload)->assertCreated();
        $this->postJson($path, $payload)->assertConflict();
        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_expired_approval_does_not_post_expense(): void
    {
        $this->policy('expenses', 'accountant');
        $this->actor(11, 'accountant');
        $payload = ['amount' => 500, 'date_paid' => '2026-12-01', 'category' => 'Supplies', 'description' => 'Milk'];
        $payload['approval_id'] = $this->postJson('/api/v1/expenses', $payload)->assertStatus(202)->json('data.approval_id');
        $this->travel(31)->minutes();
        $this->actor(12, 'accountant');
        $this->postJson('/api/v1/expenses', $payload)->assertConflict();
        $this->assertDatabaseCount('expenses', 0);
        $this->travelBack();
    }

    public function test_purchase_rules_cover_creation_status_and_receipt(): void
    {
        $this->policy('purchase_orders', 'admin', false);
        $this->actor(12, 'inventory_clerk');
        $path = '/api/v1/purchase-orders';
        $payload = ['est_total' => 1250, 'supplier' => 'Supplier'];
        $this->postJson($path, $payload)->assertForbidden();
        $id = $this->postJson($path, $payload + ['status' => 'pending'])->assertCreated()->json('data.id');
        $this->patchJson("$path/$id/status", ['status' => 'approved'])->assertForbidden();
        $this->postJson("$path/$id/receive")->assertForbidden();
        $this->assertDatabaseHas('purchase_orders', ['id' => $id, 'status' => 'pending']);
        $this->actor(13, 'admin');
        $this->patchJson("$path/$id/status", ['status' => 'approved'])->assertOk();
    }

    public function test_policy_outage_is_not_an_implicit_approval(): void
    {
        $this->actor(12, 'accountant');
        config(['services.auth.internal_token' => 'internal-test']);
        Http::fake(['*' => Http::response([], 500)]);
        $this->postJson('/api/v1/expenses', ['amount' => 500, 'date_paid' => '2026-12-01',
            'category' => 'Supplies', 'description' => 'Milk'])->assertStatus(503);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_report_endpoint_scopes_outlets_sales_and_stock(): void
    {
        config(['services.auth.internal_token' => 'internal-test']);
        $uuid = (string) Str::uuid();
        $foreign = (string) Str::uuid();
        foreach ([[$uuid, 10], [$foreign, 11], [(string) Str::uuid(), 10]] as [$key, $tenant]) {
            $id = DB::table('outlets')->insertGetId(['tenant_id' => $tenant, 'name' => 'Outlet', 'uuid' => $key, 'code' => Str::random(8)]);
            DB::table('sales')->insert(['tenant_id' => $tenant, 'outlet_id' => $id, 'register_id' => 1,
                'user_id' => 12, 'receipt_number' => Str::random(), 'idempotency_key' => Str::random(),
                'subtotal' => 30, 'grand_total' => 30, 'created_at' => '2026-12-02 13:00:00']);
        }
        foreach ([10, 11] as $tenant) {
            DB::table('products')->insert(['tenant_id' => $tenant, 'sku' => 'SKU'.$tenant, 'name' => 'Test']);
        }
        $data = ['tenant_id' => 10, 'report_type' => 'executive_kpi', 'outlet_uuids' => [$uuid],
            'from' => '2026-12-01 17:00:00', 'until' => '2026-12-02 17:00:00'];
        $path = '/api/v1/internal/organization-report';
        $this->postJson($path, $data)->assertUnauthorized();
        $this->withHeader('X-Internal-Service-Token', 'internal-test');
        $this->postJson($path, ['outlet_uuids' => [$foreign]] + $data)->assertUnprocessable();
        $this->postJson($path, $data)->assertOk()->assertJsonPath('data.sales.0.transactions', 1)
            ->assertJsonPath('data.low_stock_count', 1)->assertJsonPath('data.low_stock.0.sku', 'SKU10');
    }
}
