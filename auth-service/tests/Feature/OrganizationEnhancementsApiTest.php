<?php

namespace Tests\Feature;

use App\Http\Controllers\Hrm\HrmPolicyHolidayLeaveController;
use App\Jobs\SendOrganizationReport;
use App\Models\Auth\User;
use App\Models\Organization\Outlet;
use App\Models\Organization\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganizationEnhancementsApiTest extends TestCase
{
    use RefreshDatabase;

    private function createTenant(string $name): Tenant
    {
        return Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'currency' => 'USD',
            'email' => 'contact@'.Str::slug($name).'.test',
            'status' => 'active',
            'client_tier' => 'pro',
        ]);
    }

    private function createUser(Tenant $tenant, string $role): User
    {
        return User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => ucfirst($role).' User',
            'email' => $role.'-'.Str::random(6).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    public function test_missing_organization_records_return_not_found(): void
    {
        $tenant = $this->createTenant('Missing records');
        $owner = $this->createUser($tenant, 'organization');
        Sanctum::actingAs($owner);
        $outlet = Outlet::create(['tenant_id' => $tenant->id, 'name' => 'First', 'code' => 'A']);

        $this->postJson('/api/v1/tenants/billing/upgrade', ['plan_id' => 999999])->assertNotFound();
        $this->postJson('/api/v1/tenants/switch-outlet', ['outlet_id' => 999999])->assertNotFound();
        $this->postJson('/api/v1/tenants/domains/999999/verify')->assertNotFound();
        $this->getJson('/api/v1/tenants/export-data/999999/download')->assertNotFound();
        $this->getJson('/api/v1/outlets/999999/hours')->assertNotFound();
        $this->deleteJson('/api/v1/organization/scheduled-reports/999999')->assertNotFound();

        $transfer = ['user_id' => 999999, 'effective_date' => now()->toDateString()];
        $this->postJson('/api/v1/outlets/999999/transfer-staff', $transfer)->assertNotFound();
        $this->postJson("/api/v1/outlets/{$outlet->id}/transfer-staff", $transfer)->assertNotFound();
    }

    public function test_legacy_alias_cannot_hide_role_ownership(): void
    {
        $tenant = $this->createTenant('Tenant A');
        $other = $this->createTenant('Tenant B');
        Sanctum::actingAs($this->createUser($tenant, 'organization'));
        foreach ([null, $tenant->id] as $alias) {
            $uuid = (string) Str::uuid();
            $id = DB::table('roles')->insertGetId([
                'tenant_id' => $other->id, 'company_id' => $alias, 'uuid' => $uuid,
                'name' => 'Foreign', 'slug' => Str::random(),
            ]);
            $this->postJson("/api/v1/roles/$id/clone")->assertNotFound();
            $this->postJson("/api/v1/roles/$uuid/clone")->assertNotFound();
            $this->getJson('/api/v1/roles')->assertOk()->assertJsonMissing(['uuid' => $uuid]);
        }
    }

    public function test_manager_can_only_change_hours_at_assigned_branch(): void
    {
        $tenant = $this->createTenant('Branches');
        $first = Outlet::create(['tenant_id' => $tenant->id, 'name' => 'First', 'code' => 'A']);
        $second = Outlet::create(['tenant_id' => $tenant->id, 'name' => 'Second', 'code' => 'B']);
        $manager = $this->createUser($tenant, 'outlet_manager');
        $manager->pendingOutletUuid = $first->uuid;
        Sanctum::actingAs($manager);
        $hours = ['timezone' => 'Asia/Phnom_Penh', 'weekly_hours' => array_fill_keys(
            ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], ['is_open' => false]
        )];
        $this->putJson("/api/v1/outlets/{$second->uuid}/hours", $hours)->assertForbidden();
        $this->assertDatabaseCount('outlet_operating_hours', 0);
        $this->putJson("/api/v1/outlets/{$first->id}/hours", $hours)->assertOk();
    }

    public function test_only_pending_unexpired_workspace_invites_count(): void
    {
        $tenant = $this->createTenant('Invite');
        $owner = $this->createUser($tenant, 'organization');
        Sanctum::actingAs($owner);
        $id = DB::table('user_invitations')->insertGetId([
            'tenant_id' => $tenant->id, 'email' => 'staff@example.test', 'invited_by' => $owner->id,
            'token_hash' => Str::random(64), 'expires_at' => now()->subDay(),
        ]);
        $path = '/api/v1/organization/onboarding-status';
        $this->getJson($path)->assertJsonPath('data.steps.3.completed', false);
        DB::table('user_invitations')->where('id', $id)->update(['expires_at' => now()->addDay()]);
        $this->getJson($path)->assertJsonPath('data.steps.3.completed', true);
        DB::table('user_invitations')->where('id', $id)->update(['accepted_at' => now()]);
        $this->getJson($path)->assertJsonPath('data.steps.3.completed', false);
    }

    public function test_internal_policy_uses_highest_applicable_saved_threshold(): void
    {
        $tenant = $this->createTenant('Approvals');
        config(['services.internal.token' => 'test-internal']);
        $path = '/api/v1/internal/approval-rule';
        $payload = ['tenant_id' => $tenant->id, 'domain' => 'expenses', 'amount' => 500];
        $this->postJson($path, $payload)->assertUnauthorized();
        $this->withHeader('X-Internal-Service-Token', 'test-internal');
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('data.rule', null);
        Sanctum::actingAs($this->createUser($tenant, 'organization'));
        $rule = ['domain' => 'expenses', 'min_amount' => 100, 'required_role' => 'accountant'];
        $this->putJson('/api/v1/organization/approval-rules', ['rules' => [$rule, $rule]])->assertUnprocessable();
        $this->putJson('/api/v1/organization/approval-rules', ['rules' => [$rule,
            ['domain' => 'expenses', 'min_amount' => 500, 'required_role' => 'admin', 'require_dual_approval' => true],
        ]])->assertOk();
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('data.rule.required_role', 'admin');
        $payload['amount'] = 499.99;
        $this->postJson($path, $payload)->assertJsonPath('data.rule.required_role', 'accountant');
        $payload['amount'] = 99.99;
        $this->postJson($path, $payload)->assertJsonPath('data.rule', null);
    }

    public function test_two_distinct_leave_approvers_are_required_before_debiting_balance(): void
    {
        $tenant = $this->createTenant('Leaves');
        $owner = $this->createUser($tenant, 'organization');
        Sanctum::actingAs($owner);
        $this->putJson('/api/v1/organization/approval-rules', ['rules' => [
            ['domain' => 'leave_requests', 'min_amount' => 0, 'required_role' => 'admin', 'require_dual_approval' => true],
        ]])->assertOk();
        HrmPolicyHolidayLeaveController::ensureDefaultLeaveTypes($tenant->id);
        $type = DB::table('hrm_leave_types')->where('tenant_id', $tenant->id)->where('code', 'annual')->value('id');
        $employee = DB::table('employees')->insertGetId(['tenant_id' => $tenant->id, 'employee_code' => 'LEAVE',
            'first_name' => 'Test', 'last_name' => 'Staff']);
        $id = DB::table('hrm_leave_requests')->insertGetId(['tenant_id' => $tenant->id, 'uuid' => (string) Str::uuid(),
            'employee_id' => $employee, 'leave_type_id' => $type, 'start_date' => '2026-12-24', 'end_date' => '2026-12-24']);
        $path = "/api/v1/hrm/leaves/$id/approve";
        $this->patchJson($path)->assertForbidden();
        Sanctum::actingAs($this->createUser($tenant, 'admin'));
        $this->patchJson($path)->assertStatus(202);
        $this->patchJson($path)->assertForbidden();
        $this->assertDatabaseCount('hrm_leave_balances', 0);
        Sanctum::actingAs($this->createUser($tenant, 'admin'));
        $this->patchJson($path)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('hrm_leave_balances', ['tenant_id' => $tenant->id, 'used_days' => 1]);
    }

    public function test_due_reports_run_once_for_selected_outlets_with_private_recipients(): void
    {
        config(['mail.default' => 'array', 'services.internal.token' => 'test-internal', 'services.internal.operations_app_key' => 'test-app']);
        Http::fake(['*/internal/organization-report' => function ($request) {
            $this->assertSame([$this->reportOutlet], $request['outlet_uuids']);
            $this->assertTrue($request->hasHeader('X-Internal-Service-Token', 'test-internal'));
            $this->assertTrue($request->hasHeader('X-App-Key', 'test-app'));

            return Http::response(['tenant_id' => $request['tenant_id'], 'status' => 'success', 'data' => [
                'sales' => [['currency' => 'USD', 'transactions' => 3, 'revenue' => 42, 'discounts' => 1]],
                'low_stock_count' => 0, 'low_stock' => [],
            ]]);
        }]);
        $this->travelTo(now()->parse('2026-12-06 23:00:00 UTC'));
        $tenant = $this->createTenant('Reports');
        $outlet = Outlet::create(['tenant_id' => $tenant->id, 'name' => 'First', 'code' => 'R']);
        $this->reportOutlet = $outlet->uuid;
        Sanctum::actingAs($this->createUser($tenant, 'organization'));
        $data = ['name' => 'Weekly report', 'report_type' => 'executive_kpi', 'frequency' => 'weekly',
            'day_of_week' => 1, 'send_time' => '08:00', 'outlet_ids' => [$outlet->id],
            'recipients' => ['first@example.test', 'second@example.test']];
        $path = '/api/v1/organization/scheduled-reports';
        $this->postJson($path, $data)->assertCreated();
        $this->postJson($path, ['is_active' => false] + $data)->assertCreated();
        $this->postJson($path, ['frequency' => 'monthly'] + $data)->assertCreated();
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->artisan('organization:send-reports')->assertSuccessful();
        $this->assertCount(0, $transport->messages());
        $this->travel(2)->hours();
        $this->artisan('organization:send-reports')->assertSuccessful();
        $this->artisan('organization:send-reports')->assertSuccessful();
        $this->assertCount(1, $transport->messages());
        $email = $transport->messages()->first()->getOriginalMessage();
        $this->assertStringContainsString('USD 42.00', $email->getTextBody());
        $this->assertCount(2, $email->getBcc());
        $this->assertEmpty($email->getTo());
        Http::assertSentCount(1);
        $this->travelBack();
    }

    private string $reportOutlet;

    public function test_report_worker_skips_deleted_schedules_and_does_not_mark_bad_responses_sent(): void
    {
        config(['mail.default' => 'array', 'services.internal.token' => 'test-internal']);
        Http::fake(['*' => Http::response(['status' => 'success', 'tenant_id' => -1, 'data' => ['sales' => []]])]);
        $tenant = $this->createTenant('Retry');
        Sanctum::actingAs($this->createUser($tenant, 'organization'));
        $path = '/api/v1/organization/scheduled-reports';
        $uuid = $this->postJson($path, ['name' => 'Sales summary', 'report_type' => 'sales_summary',
            'frequency' => 'daily', 'recipients' => ['owner@example.test']])->assertCreated()->json('data.uuid');
        $job = new SendOrganizationReport($uuid, '2026-12-01');
        try {
            app()->call([$job, 'handle']);
            $this->fail('Mismatched report tenant should fail delivery.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Operations report unavailable.', $e->getMessage());
        }
        $this->assertDatabaseHas('organization_scheduled_reports', ['uuid' => $uuid, 'last_sent_at' => null]);
        $this->deleteJson("$path/$uuid")->assertOk();
        app()->call([$job, 'handle']);
        Http::assertSentCount(1);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_unauthenticated_and_cashier_requests_are_blocked(): void
    {
        $this->getJson('/api/v1/organization/onboarding-status')->assertStatus(401);
        $this->getJson('/api/v1/organization/approval-rules')->assertStatus(401);
        $this->getJson('/api/v1/organization/templates')->assertStatus(401);
        $this->getJson('/api/v1/organization/scheduled-reports')->assertStatus(401);
        $this->postJson('/api/v1/roles/1/clone')->assertStatus(401);

        $tenant = $this->createTenant('Guard Cafe');
        $cashier = $this->createUser($tenant, 'cashier');

        Sanctum::actingAs($cashier);
        $this->getJson('/api/v1/organization/onboarding-status')->assertStatus(403);
        $this->putJson('/api/v1/organization/approval-rules', [])->assertStatus(403);
        $this->putJson('/api/v1/organization/templates', [])->assertStatus(403);
        $this->postJson('/api/v1/organization/scheduled-reports', [])->assertStatus(403);
        $this->postJson('/api/v1/roles/1/clone')->assertStatus(403);
    }

    public function test_role_clone_and_presets_copy_permissions_and_block_foreign_or_platform_roles(): void
    {
        $tenantA = $this->createTenant('Clone A');
        $tenantB = $this->createTenant('Clone B');
        $ownerA = $this->createUser($tenantA, 'organization');

        $permId = DB::table('permissions')->insertGetId([
            'name' => 'View Reports',
            'slug' => 'reports.view',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $platformPermId = DB::table('permissions')->insertGetId([
            'name' => 'Platform Admin',
            'slug' => 'platform.admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sourceRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA->id,
            'company_id' => $tenantA->id,
            'name' => 'Shift Lead',
            'slug' => 'shift_lead_'.Str::random(4),
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('role_permissions')->insert([
            ['role_id' => $sourceRoleId, 'permission_id' => $permId],
            ['role_id' => $sourceRoleId, 'permission_id' => $platformPermId],
        ]);

        $foreignRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantB->id,
            'company_id' => $tenantB->id,
            'name' => 'Foreign Role',
            'slug' => 'foreign_'.Str::random(4),
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($ownerA);

        $this->getJson('/api/v1/roles/presets')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $cloned = $this->postJson("/api/v1/roles/{$sourceRoleId}/clone", [
            'name' => 'Senior Shift Lead',
        ])->assertStatus(201);

        // Strips platform.* permission and preserves tenant-safe permission
        $this->assertSame([$permId], $cloned->json('data.permission_ids'));
        $this->assertSame('Senior Shift Lead', $cloned->json('data.name'));

        // Foreign tenant role cannot be cloned
        $this->postJson("/api/v1/roles/{$foreignRoleId}/clone", ['name' => 'Stolen'])
            ->assertStatus(404);
    }

    public function test_onboarding_status_outlet_hours_approval_rules_templates_and_scheduled_reports(): void
    {
        $tenant = $this->createTenant('Sunny Organization');
        $otherTenant = $this->createTenant('Other Org');
        $owner = $this->createUser($tenant, 'organization');

        $outlet = Outlet::create([
            'tenant_id' => $tenant->id,
            'name' => 'Toul Kork',
            'code' => 'TK-01',
            'is_active' => true,
        ]);
        $foreignOutlet = Outlet::create([
            'tenant_id' => $otherTenant->id,
            'name' => 'Foreign Branch',
            'code' => 'FB-01',
            'is_active' => true,
        ]);

        Sanctum::actingAs($owner);

        // #17 Onboarding status
        $this->getJson('/api/v1/organization/onboarding-status')
            ->assertOk()
            ->assertJsonPath('data.total_count', 5);

        // #18 Outlet operating hours & holiday closures (and cross-tenant 404)
        $this->getJson("/api/v1/outlets/{$foreignOutlet->id}/hours")->assertStatus(404);
        $this->putJson("/api/v1/outlets/{$outlet->uuid}/hours", [
            'timezone' => 'Asia/Phnom_Penh',
            'weekly_hours' => [
                'mon' => ['is_open' => true, 'open_time' => '07:30', 'close_time' => '21:30'],
                'tue' => ['is_open' => true, 'open_time' => '07:30', 'close_time' => '21:30'],
                'wed' => ['is_open' => true, 'open_time' => '07:30', 'close_time' => '21:30'],
                'thu' => ['is_open' => true, 'open_time' => '07:30', 'close_time' => '21:30'],
                'fri' => ['is_open' => true, 'open_time' => '07:30', 'close_time' => '22:00'],
                'sat' => ['is_open' => true, 'open_time' => '08:00', 'close_time' => '22:00'],
                'sun' => ['is_open' => false, 'open_time' => '08:00', 'close_time' => '20:00'],
            ],
            'holiday_closures' => [
                ['date' => '2026-04-14', 'name' => 'Khmer New Year', 'is_closed' => true],
            ],
        ])->assertOk()
            ->assertJsonPath('data.weekly_hours.mon.open_time', '07:30')
            ->assertJsonPath('data.holiday_closures.0.name', 'Khmer New Year');

        // #19 Approval rules matrix
        $this->putJson('/api/v1/organization/approval-rules', [
            'rules' => [
                ['domain' => 'purchase_orders', 'min_amount' => 1000, 'required_role' => 'admin', 'require_dual_approval' => true],
                ['domain' => 'pos_voids', 'min_amount' => 25, 'required_role' => 'supervisor', 'require_dual_approval' => false],
            ],
        ])->assertOk()
            ->assertJsonPath('data.0.min_amount', 1000);

        $this->getJson('/api/v1/organization/approval-rules')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // #20 Document templates
        $this->putJson('/api/v1/organization/templates', [
            'letterhead_title' => 'Sunny Cafe Co., Ltd.',
            'footer_text' => 'Thank you for visiting Sunny Cafe!',
            'tax_id_label' => 'VAT TIN',
            'language' => 'bilingual',
            'paper_size' => '80mm',
            'show_logo' => true,
            'show_qr_code' => true,
        ])->assertOk()
            ->assertJsonPath('data.language', 'bilingual');

        $this->getJson('/api/v1/organization/templates')
            ->assertOk()
            ->assertJsonPath('data.letterhead_title', 'Sunny Cafe Co., Ltd.');

        // #21 Scheduled reports (blocks foreign outlet_ids)
        $this->postJson('/api/v1/organization/scheduled-reports', [
            'name' => 'Bad Report',
            'report_type' => 'executive_kpi',
            'frequency' => 'weekly',
            'recipients' => ['boss@sunny.test'],
            'outlet_ids' => [$foreignOutlet->id],
        ])->assertStatus(422);

        $createdReport = $this->postJson('/api/v1/organization/scheduled-reports', [
            'name' => 'Weekly Executive Digest',
            'report_type' => 'executive_kpi',
            'frequency' => 'weekly',
            'day_of_week' => 1,
            'send_time' => '08:30',
            'recipients' => ['owner@sunny.test', 'finance@sunny.test'],
            'outlet_ids' => [$outlet->id],
        ])->assertStatus(201);

        $reportUuid = $createdReport->json('data.uuid');
        $this->getJson('/api/v1/organization/scheduled-reports')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->deleteJson("/api/v1/organization/scheduled-reports/{$reportUuid}")
            ->assertOk();
    }
}
