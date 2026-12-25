<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\Security\SecurityEvent;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityEventsAndAuditLogsHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function createTenant(string $name, string $slug): int
    {
        return DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'slug' => $slug,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_sec_01_tenant_scoped_super_admin_cannot_view_other_tenants_security_events(): void
    {
        $tenantA = $this->createTenant('Sec Org A', 'sec-org-a');
        $tenantB = $this->createTenant('Sec Org B', 'sec-org-b');

        $eventA = SecurityEvent::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'event_type' => 'auth_failure',
            'severity' => 'medium',
            'outcome' => 'blocked',
            'rule_code' => 'SEC_A',
            'summary' => 'Tenant A event',
            'ip_address' => '198.51.100.10',
            'status_code' => 401,
            'occurred_at' => now(),
        ]);

        $eventB = SecurityEvent::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'event_type' => 'auth_failure',
            'severity' => 'high',
            'outcome' => 'blocked',
            'rule_code' => 'SEC_B',
            'summary' => 'Tenant B secret event',
            'ip_address' => '198.51.100.20',
            'status_code' => 403,
            'occurred_at' => now(),
        ]);

        // Create a tenant-scoped super_admin role inside Tenant A (NOT platform super admin)
        $tenantSuperRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'company_id' => $tenantA,
            'name' => 'Tenant A Super Admin',
            'slug' => 'super_admin',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tenantSuperUser = User::factory()->create(['is_active' => true]);
        DB::table('tenant_users')->insert([
            'tenant_id' => $tenantA,
            'user_id' => $tenantSuperUser->id,
            'status' => 'active',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_roles')->insert([
            'user_id' => $tenantSuperUser->id,
            'role_id' => $tenantSuperRoleId,
            'tenant_id' => $tenantA,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($tenantSuperUser, ['*']);

        // List must contain only Tenant A event, even if tenant_id=tenantB is requested
        $listRes = $this->getJson("/api/v1/security-events?tenant_id={$tenantB}")->assertOk();
        $ids = collect($listRes->json('data'))->pluck('id')->all();
        $this->assertContains($eventA->id, $ids);
        $this->assertNotContains($eventB->id, $ids);

        // Stats must count only Tenant A
        $statsRes = $this->getJson("/api/v1/security-events/stats?tenant_id={$tenantB}")->assertOk();
        $this->assertSame(1, (int) $statsRes->json('data.total_events'));

        // Show must block Tenant B event
        $this->getJson("/api/v1/security-events/{$eventB->id}")->assertStatus(404);
    }

    public function test_sec_02_security_events_invalid_dates_return_422_instead_of_500(): void
    {
        $tenantId = $this->createTenant('Date Valid Org', 'date-valid-org');
        $admin = User::factory()->inWorkspace()->create([
            'role' => 'organization',
            'tenant_id' => $tenantId,
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/v1/security-events?from_date=not-a-valid-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from_date']);

        $this->getJson('/api/v1/security-events?to_date=invalid-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to_date']);
    }

    public function test_aud_01_and_aud_02_null_tenant_non_platform_admin_fails_closed_on_audit_logs(): void
    {
        $tenantA = $this->createTenant('Audit Org A', 'audit-org-a');
        $tenantB = $this->createTenant('Audit Org B', 'audit-org-b');

        DB::table('audit_logs')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantA,
                'action' => 'tenant_a.action',
                'module' => 'security',
                'ip_address' => '192.0.2.1',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantB,
                'action' => 'tenant_b.action',
                'module' => 'security',
                'ip_address' => '192.0.2.2',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => null,
                'action' => 'platform.secret_action',
                'module' => 'platform',
                'ip_address' => '192.0.2.3',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Non-platform org admin with NO tenant membership (tenant_id = null)
        $orphanAdmin = User::factory()->create(['is_active' => true]);
        $orgRoleId = DB::table('roles')->where('slug', 'organization')->value('id');
        DB::table('user_roles')->insert([
            'user_id' => $orphanAdmin->id,
            'role_id' => $orgRoleId,
            'tenant_id' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($orphanAdmin, ['*']);

        // Both /audit-logs and /admin/audit-logs must fail closed (403) instead of leaking all or platform logs
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
        $this->getJson('/api/v1/admin/audit-logs')->assertStatus(403);
    }

    public function test_aud_03_and_aud_04_audit_logs_redact_raw_payloads_and_support_tenant_scoping_and_filters(): void
    {
        $tenantA = $this->createTenant('Redact Org A', 'redact-org-a');
        $tenantB = $this->createTenant('Redact Org B', 'redact-org-b');

        // Raw DB insert simulating legacy unredacted audit row
        DB::table('audit_logs')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantA,
                'action' => 'user.password_changed',
                'module' => 'auth',
                'ip_address' => '198.51.100.5',
                'payload' => json_encode([
                    'password' => 'SuperSecret123!',
                    'api_token' => 'tok_live_secret_999',
                    'note' => 'safe_value',
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantB,
                'action' => 'tenant_b.private_event',
                'module' => 'auth',
                'ip_address' => '198.51.100.6',
                'payload' => json_encode(['note' => 'tenant_b_only']),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $adminA = User::factory()->inWorkspace()->create([
            'role' => 'organization',
            'tenant_id' => $tenantA,
            'is_active' => true,
        ]);

        Sanctum::actingAs($adminA, ['*']);

        $res = $this->getJson('/api/v1/audit-logs?module=auth&per_page=10')->assertOk();
        $rows = $res->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('user.password_changed', $rows[0]['action']);
        $this->assertSame('safe_value', $rows[0]['payload']['note']);
        $this->assertNotSame('SuperSecret123!', $rows[0]['payload']['password']);
        $this->assertNotSame('tok_live_secret_999', $rows[0]['payload']['api_token']);
        $this->assertSame(1, (int) $res->json('meta.total'));

        // Invalid date filter returns 422
        $this->getJson('/api/v1/audit-logs?from_date=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from_date']);
    }
}
