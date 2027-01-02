<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\Security\AuditLog;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UnifiedAuditLogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Config::set('services.internal.operations_url', 'http://operations-internal.test/api/v1');
        Config::set('services.internal.token', 'test_internal_token_2027');
    }

    private function createPlatformSuperAdmin(): User
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Platform HQ',
            'slug' => 'platform-hq-'.Str::lower(Str::random(6)),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => 'Platform Super Admin',
            'email' => 'sa-audit-'.Str::lower(Str::random(6)).'@codebridge.test',
            'password' => bcrypt('Password123!'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $roleId = DB::table('roles')
            ->where('slug', 'super_admin')
            ->whereNull('tenant_id')
            ->value('id');

        DB::table('user_roles')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    public function test_audit_logs_endpoint_merges_operations_service_logs_chronologically(): void
    {
        $admin = $this->createPlatformSuperAdmin();
        Sanctum::actingAs($admin);

        DB::table('audit_logs')->insert([
            'user_id' => $admin->id,
            'tenant_id' => $admin->tenant_id,
            'action' => 'auth.role.updated',
            'module' => 'security',
            'ip_address' => '198.51.100.10',
            'payload' => json_encode(['role' => 'cashier']),
            'created_at' => '2027-01-02 10:00:00',
            'updated_at' => '2027-01-02 10:00:00',
        ]);

        Http::fake([
            'http://operations-internal.test/api/v1/internal/audit-logs*' => Http::response([
                'status' => 'success',
                'data' => [
                    [
                        'id' => 'ops-55',
                        'user_id' => 9,
                        'user_name' => 'Sok Manager',
                        'tenant_id' => $admin->tenant_id,
                        'action' => 'catalog.product.status_updated',
                        'module' => 'catalog',
                        'ip_address' => '198.51.100.55',
                        'payload' => ['auditable_id' => 42, 'source' => 'operations-service'],
                        'created_at' => '2027-01-02 10:05:00',
                    ],
                ],
                'meta' => ['total' => 1],
            ], 200),
        ]);

        $response = $this->getJson('/api/v1/audit-logs?per_page=25')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonCount(2, 'data');

        // Newer operations-service entry appears first, followed by auth-service entry
        $this->assertSame('ops-55', $response->json('data.0.id'));
        $this->assertSame('catalog.product.status_updated', $response->json('data.0.action'));
        $this->assertSame('auth.role.updated', $response->json('data.1.action'));
    }

    public function test_audit_logs_endpoint_degrades_gracefully_when_operations_service_fails(): void
    {
        $admin = $this->createPlatformSuperAdmin();
        Sanctum::actingAs($admin);

        AuditLog::create([
            'user_id' => $admin->id,
            'tenant_id' => $admin->tenant_id,
            'action' => 'auth.login.success',
            'module' => 'auth',
            'ip_address' => '198.51.100.11',
            'payload' => ['channel' => 'web'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::fake([
            'http://operations-internal.test/api/v1/internal/audit-logs*' => Http::response(['status' => 'error'], 503),
        ]);

        $this->getJson('/api/v1/audit-logs?per_page=25')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action', 'auth.login.success');
    }
}
