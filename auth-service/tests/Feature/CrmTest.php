<?php

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use App\Models\System\Permission;
use App\Models\System\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CrmTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test CRM endpoints require authentication.
     */
    public function test_crm_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/crm/deals')->assertStatus(401);
        $this->getJson('/api/v1/crm/leads')->assertStatus(401);
        $this->getJson('/api/v1/attendance')->assertStatus(401);
    }

    /**
     * Test a workspace administrator can use CRM and attendance.
     */
    public function test_workspace_admin_can_access_crm_and_attendance(): void
    {
        $user = User::factory()->inWorkspace()->create(['role' => 'admin']);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/v1/crm/deals')->assertStatus(200);
        $this->getJson('/api/v1/crm/leads')->assertStatus(200);
        $this->getJson('/api/v1/crm/activities')->assertStatus(200);
        $this->getJson('/api/v1/crm/kpis')->assertOk();
        $this->getJson('/api/v1/attendance')->assertStatus(200);
    }

    public function test_workspace_users_without_pipeline_permission_cannot_access_crm(): void
    {
        foreach (['customer', 'cashier', 'employee'] as $role) {
            $user = User::factory()->inWorkspace()->create(['role' => $role]);
            Sanctum::actingAs($user, ['*']);

            foreach (['deals', 'leads', 'activities', 'kpis'] as $resource) {
                $this->getJson("/api/v1/crm/{$resource}")->assertForbidden()->assertJsonPath('code', 'ACCESS_DENIED');
            }

            $this->postJson('/api/v1/crm/deals', ['title' => 'Example deal', 'value' => 20])->assertForbidden();
            $this->putJson('/api/v1/crm/deals/1', ['title' => 'Updated deal'])->assertForbidden();
            $this->deleteJson('/api/v1/crm/deals/1')->assertForbidden();
            $this->postJson('/api/v1/crm/leads', ['name' => 'Example lead'])->assertForbidden();
            $this->postJson('/api/v1/crm/activities', [
                'type' => 'note', 'title' => 'Example note', 'summary' => 'Meeting booked.',
            ])->assertForbidden();
        }

        $this->getJson('/api/v1/attendance')->assertOk();
        $this->assertDatabaseCount('deals', 0);
        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('crm_activities', 0);
    }

    public function test_scoped_pipeline_permission_allows_an_assigned_user_to_manage_crm(): void
    {
        $tenantId = Tenant::create(['name' => 'Sales team', 'slug' => (string) Str::uuid(), 'status' => 'active'])->id;
        $role = Role::create([
            'tenant_id' => $tenantId,
            'uuid' => (string) Str::uuid(),
            'name' => 'Sales representative',
            'slug' => 'sales_representative',
            'parent_role' => 'employee',
            'is_active' => true,
        ]);
        $permission = Permission::firstOrCreate(
            ['slug' => 'crm.leads.manage'],
            ['name' => 'crm.leads.manage'],
        );
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['tenant_id' => $tenantId, 'role_id' => $role->id]);
        $otherUser = User::factory()->inWorkspace()->create();
        DB::table('deals')->insert(['tenant_id' => $otherUser->tenant_id, 'title' => 'Other workspace', 'value' => 25]);

        Sanctum::actingAs($user, ['*']);
        $deal = $this->postJson('/api/v1/crm/deals', ['title' => 'Local deal', 'value' => 20])
            ->assertCreated()->assertJsonPath('data.tenant_id', $user->tenant_id)->json('data.id');

        $this->getJson('/api/v1/crm/deals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $deal);
    }
}
