<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: SuperAdmin-Platform - Feature & security tests for BE #7, #8, #14, #15, #20, #26, #27, #28, #39, #40, #41
 */

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminPlatformSuiteTest extends TestCase
{
    use RefreshDatabase;

    private function makeSuperAdmin(): User
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function makeTenant(array $overrides = []): object
    {
        $id = DB::table('tenants')->insertGetId(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'Acme Corp',
            'slug' => 'acme-'.Str::lower(Str::random(6)),
            'client_tier' => 'business_runner',
            'status' => 'active',
            'currency' => 'USD',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return DB::table('tenants')->where('id', $id)->first();
    }

    private function makeProvider(array $overrides = []): PaymentProviderAccount
    {
        return PaymentProviderAccount::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'Bakong Primary',
            'provider' => 'bakong_khqr',
            'merchant_id' => 'MRC-12345',
            'environment' => 'sandbox',
            'api_base_url' => 'https://api-bakong.example.test',
            'api_key_encrypted' => Crypt::encryptString('super-secret-api-key-1234'),
            'is_active' => true,
        ], $overrides));
    }

    public function test_non_super_admin_receives_403_on_all_new_endpoints(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        Sanctum::actingAs($user, ['*']);
        $tenant = $this->makeTenant();

        $this->postJson("/api/v1/super-admin/impersonate/{$tenant->id}")->assertStatus(403);
        $this->putJson("/api/v1/super-admin/tenants/{$tenant->id}/trial", ['days' => 7, 'reason' => 'Test reason'])->assertStatus(403);
        $this->getJson('/api/v1/super-admin/gateways')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/analytics/revenue')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/analytics/tenant-health')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/platform/orders')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/feature-flags')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/infrastructure/backups')->assertStatus(403);
        $this->postJson("/api/v1/super-admin/tenants/{$tenant->id}/export")->assertStatus(403);
        $this->getJson('/api/v1/super-admin/infrastructure/slow-queries')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/infrastructure/error-logs')->assertStatus(403);
        $this->getJson("/api/v1/super-admin/tenants/{$tenant->id}/domains")->assertStatus(403);
    }

    public function test_impersonation_issues_short_lived_jwt_with_claims_and_no_refresh_token(): void
    {
        $admin = $this->makeSuperAdmin();
        $tenant = $this->makeTenant();

        $res = $this->postJson("/api/v1/super-admin/impersonate/{$tenant->id}", [
            'reason' => 'Investigating billing discrepancy',
        ])->assertStatus(200)
            ->assertJsonMissingPath('data.refresh_token')
            ->assertJsonPath('data.impersonation', true)
            ->assertJsonPath('data.impersonated_by', $admin->id)
            ->assertJsonPath('data.expires_in', 900);

        $token = (string) $res->json('data.access_token');
        $claims = app(JwtService::class)->verify($token);

        $this->assertNotNull($claims);
        $this->assertTrue((bool) $claims['impersonation']);
        $this->assertSame((int) $admin->id, (int) $claims['impersonated_by']);
        $this->assertSame((int) $tenant->id, (int) $claims['tenant_id']);
        $this->assertSame((string) $tenant->uuid, (string) $claims['tenant_uuid']);
        $this->assertSame('access', $claims['token_use']);
        $this->assertLessThanOrEqual(905, (int) $claims['exp'] - (int) $claims['iat']);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'super_admin.impersonation_started',
            'tenant_id' => $tenant->id,
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'tenant_impersonation',
            'tenant_id' => $tenant->id,
        ]);
    }

    public function test_trial_override_updates_tenant_and_subscription_and_logs_event(): void
    {
        $this->makeSuperAdmin();
        $tenant = $this->makeTenant(['trial_ends_at' => now()->subDays(2)]);
        $subId = DB::table('tenant_subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'plan_name' => 'Starter',
            'status' => 'expired',
            'agreed_price' => 29.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'expires_at' => now()->subDays(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson("/api/v1/super-admin/tenants/{$tenant->id}/trial", [
            'days' => 14,
            'reason' => 'VIP onboarding extension approved',
        ])->assertStatus(200)
            ->assertJsonPath('data.subscription.status', 'trial');

        $this->assertDatabaseHas('subscription_billing_events', [
            'tenant_subscription_id' => $subId,
            'event_type' => 'trial_override',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'super_admin.tenant_trial_overridden',
            'tenant_id' => $tenant->id,
        ]);
    }

    public function test_gateways_store_encrypted_secrets_and_return_masked_only(): void
    {
        $this->makeSuperAdmin();
        $rawKey = 'sk_test_very_secret_value_998877';
        $rawWebhook = 'whsec_very_secret_value_112233';

        $createRes = $this->postJson('/api/v1/super-admin/gateways', [
            'name' => 'Stripe Global',
            'provider' => 'stripe',
            'merchant_id' => 'acct_123456',
            'environment' => 'sandbox',
            'api_base_url' => 'https://api.stripe.com',
            'api_key' => $rawKey,
            'webhook_secret' => $rawWebhook,
        ])->assertStatus(201);

        $createRes->assertDontSee($rawKey)->assertDontSee($rawWebhook);
        $this->assertTrue((bool) $createRes->json('data.has_api_key'));
        $this->assertTrue((bool) $createRes->json('data.has_webhook_secret'));

        $id = $createRes->json('data.id');
        $rawRow = DB::table('payment_provider_accounts')->where('id', $id)->first();
        $this->assertNotSame($rawKey, $rawRow->api_key_encrypted);
        $this->assertSame($rawKey, Crypt::decryptString($rawRow->api_key_encrypted));
        $this->assertSame($rawWebhook, Crypt::decryptString($rawRow->rsa_private_key_encrypted));

        $this->getJson('/api/v1/super-admin/gateways')
            ->assertStatus(200)
            ->assertDontSee($rawKey)
            ->assertDontSee($rawWebhook);

        $this->putJson("/api/v1/super-admin/gateways/{$id}", [
            'name' => 'Stripe Global Updated',
            'is_active' => false,
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Stripe Global Updated')
            ->assertJsonPath('data.is_active', false);
    }

    public function test_revenue_and_tenant_health_analytics_use_real_database_records(): void
    {
        $this->makeSuperAdmin();
        $healthyTenant = $this->makeTenant(['name' => 'Healthy Co']);
        $riskTenant = $this->makeTenant(['name' => 'Risk Co', 'status' => 'suspended']);
        $provider = $this->makeProvider();

        $user = User::factory()->create(['tenant_id' => $healthyTenant->id]);
        DB::table('tenant_users')->updateOrInsert(
            [
                'tenant_id' => $healthyTenant->id,
                'user_id' => $user->id,
            ],
            [
                'status' => 'active',
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
        DB::table('outlets')->insert([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $healthyTenant->id,
            'name' => 'Main Branch',
            'code' => 'MAIN-01',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Active monthly $100 + active yearly $1200 ($100/mo) => MRR $200, ARR $2400, ARPU $100
        $sub1 = DB::table('tenant_subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $healthyTenant->id,
            'plan_name' => 'Pro',
            'status' => 'active',
            'agreed_price' => 100.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_subscriptions')->insert([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $this->makeTenant()->id,
            'plan_name' => 'Annual Pro',
            'status' => 'active',
            'agreed_price' => 1200.00,
            'currency' => 'USD',
            'billing_cycle' => 'yearly',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_subscriptions')->insert([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $this->makeTenant()->id,
            'plan_name' => 'Trial Plan',
            'status' => 'trial',
            'agreed_price' => 0,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $churnedSub = DB::table('tenant_subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $riskTenant->id,
            'plan_name' => 'Basic',
            'status' => 'cancelled',
            'agreed_price' => 50.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'cancelled_at' => now()->subDays(5),
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays(5),
        ]);

        DB::table('subscription_payments')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'tenant_subscription_id' => $sub1,
                'provider_account_id' => $provider->id,
                'merchant_reference' => 'PAID-001',
                'expected_amount' => 100.00,
                'expected_currency' => 'USD',
                'paid_amount' => 100.00,
                'paid_currency' => 'USD',
                'status' => 'paid',
                'paid_at' => now()->subDays(3),
                'created_at' => now()->subDays(3),
                'updated_at' => now()->subDays(3),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_subscription_id' => $churnedSub,
                'provider_account_id' => $provider->id,
                'merchant_reference' => 'PEND-001',
                'expected_amount' => 50.00,
                'expected_currency' => 'USD',
                'paid_amount' => null,
                'paid_currency' => null,
                'status' => 'pending',
                'paid_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_subscription_id' => $churnedSub,
                'provider_account_id' => $provider->id,
                'merchant_reference' => 'FAIL-001',
                'expected_amount' => 50.00,
                'expected_currency' => 'USD',
                'paid_amount' => null,
                'paid_currency' => null,
                'status' => 'failed',
                'paid_at' => null,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ],
        ]);

        $rev = $this->getJson('/api/v1/super-admin/analytics/revenue')->assertStatus(200);
        $this->assertEquals(200.0, (float) $rev->json('data.mrr'));
        $this->assertEquals(2400.0, (float) $rev->json('data.arr'));
        $this->assertEquals(100.0, (float) $rev->json('data.arpu'));
        $this->assertSame(2, $rev->json('data.active_subscribers'));
        $this->assertSame(1, $rev->json('data.trial_subscribers'));
        $this->assertSame(1, $rev->json('data.churned_subscribers'));
        $this->assertEquals(33.33, (float) $rev->json('data.churn_rate_pct'));
        $this->assertEquals(100.0, (float) $rev->json('data.total_collected_30d'));
        $this->assertEquals(50.0, (float) $rev->json('data.pending_orders_amount'));

        $health = $this->getJson('/api/v1/super-admin/analytics/tenant-health')->assertStatus(200);
        $items = collect($health->json('data.items'))->keyBy('tenant_id');
        $this->assertSame('healthy', $items[$healthyTenant->id]['risk_band']);
        $this->assertSame('critical', $items[$riskTenant->id]['risk_band']);
        $this->assertSame(1, $items[$riskTenant->id]['failed_payments_30d']);
    }

    public function test_orders_approve_reject_idempotency_and_invoice_xss_escaping(): void
    {
        $this->makeSuperAdmin();
        $tenant = $this->makeTenant(['name' => '<script>alert("xss")</script> Acme']);
        $provider = $this->makeProvider();
        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Enterprise',
            'slug' => 'ent-'.Str::lower(Str::random(5)),
            'price' => 99.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('platform_modules')->insertOrIgnore([
            'id' => 'pos-core',
            'name' => 'POS Core',
            'category' => 'operations',
            'description' => 'POS',
            'icon' => 'box',
            'href' => '/pos',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscription_plan_modules')->insert([
            'plan_id' => $planId,
            'module_id' => 'pos-core',
        ]);

        $subId = DB::table('tenant_subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'plan_id' => $planId,
            'plan_name' => 'Enterprise',
            'status' => 'pending',
            'agreed_price' => 99.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $approveOrderId = DB::table('subscription_payments')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_subscription_id' => $subId,
            'provider_account_id' => $provider->id,
            'merchant_reference' => 'ORD-APP-1',
            'expected_amount' => 99.00,
            'expected_currency' => 'USD',
            'status' => 'awaiting_verification',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $rejectOrderId = DB::table('subscription_payments')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_subscription_id' => $subId,
            'provider_account_id' => $provider->id,
            'merchant_reference' => 'ORD-REJ-1',
            'expected_amount' => 99.00,
            'expected_currency' => 'USD',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson("/api/v1/super-admin/platform/orders/{$approveOrderId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.payment.status', 'paid')
            ->assertJsonPath('data.subscription.status', 'active');

        // Re-approving paid order must return 422
        $this->postJson("/api/v1/super-admin/platform/orders/{$approveOrderId}/approve")
            ->assertStatus(422);

        // Module synced
        $this->assertDatabaseHas('tenant_modules', [
            'tenant_id' => $tenant->id,
            'module_id' => 'pos-core',
            'is_active' => true,
        ]);

        // Reject pending order stores reason
        $this->postJson("/api/v1/super-admin/platform/orders/{$rejectOrderId}/reject", [
            'reason' => 'Receipt mismatch',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.notes', 'Receipt mismatch');

        // Invoice HTML must escape script tags
        $invRes = $this->get("/api/v1/super-admin/platform/orders/{$approveOrderId}/invoice")
            ->assertStatus(200);
        $this->assertStringNotContainsString('<script>alert("xss")</script>', $invRes->getContent());
        $this->assertStringContainsString('&lt;script&gt;', $invRes->getContent());
    }

    public function test_feature_flags_crud_and_validation(): void
    {
        $this->makeSuperAdmin();

        $this->postJson('/api/v1/super-admin/feature-flags', [
            'key' => 'INVALID KEY!',
            'name' => 'Bad',
        ])->assertStatus(422);

        $created = $this->postJson('/api/v1/super-admin/feature-flags', [
            'key' => 'pos.offline_sync_v2',
            'name' => 'Offline Sync V2',
            'is_enabled' => true,
            'rollout_pct' => 25,
            'target_tiers' => ['enterprise'],
            'target_tenant_ids' => [1, 2],
        ])->assertStatus(201)
            ->assertJsonPath('data.key', 'pos.offline_sync_v2')
            ->assertJsonPath('data.rollout_pct', 25);

        $id = $created->json('data.id');

        $this->getJson('/api/v1/super-admin/feature-flags')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->putJson("/api/v1/super-admin/feature-flags/{$id}", [
            'is_enabled' => false,
            'rollout_pct' => 100,
        ])->assertStatus(200)
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.rollout_pct', 100);

        $this->deleteJson("/api/v1/super-admin/feature-flags/{$id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('platform_feature_flags', ['id' => $id]);
    }

    public function test_backups_command_download_and_tenant_export(): void
    {
        Storage::fake('local');
        $this->makeSuperAdmin();
        $tenant = $this->makeTenant();

        $exitCode = Artisan::call('backup:run-all-tenants', ['--type' => 'scheduled']);
        $this->assertSame(0, $exitCode);

        $createRes = $this->postJson('/api/v1/super-admin/infrastructure/backups', [
            'service' => 'auth-service',
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'completed');

        $backupId = $createRes->json('data.id');
        $filePath = (string) $createRes->json('data.file_path');
        Storage::disk('local')->assertExists($filePath);

        $this->get("/api/v1/super-admin/infrastructure/backups/{$backupId}/download")
            ->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $exportRes = $this->postJson("/api/v1/super-admin/tenants/{$tenant->id}/export")
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'ready');

        $exportPath = (string) $exportRes->json('data.file_path');
        Storage::disk('local')->assertExists($exportPath);
    }

    public function test_slow_queries_and_error_logs_endpoints(): void
    {
        $this->makeSuperAdmin();
        $tenant = $this->makeTenant();

        DB::table('api_request_logs')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'request_id' => 'req-fast',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => '/api/v1/health',
                'route_name' => 'health',
                'status_code' => 200,
                'error_code' => null,
                'error_message' => null,
                'duration_ms' => 25,
                'created_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'request_id' => 'req-slow-err',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'POST',
                'path' => '/api/v1/checkout',
                'route_name' => 'checkout',
                'status_code' => 500,
                'error_code' => 'SERVER_ERR',
                'error_message' => 'Simulated timeout',
                'duration_ms' => 1450,
                'created_at' => now(),
            ],
        ]);

        $slow = $this->getJson('/api/v1/super-admin/infrastructure/slow-queries?threshold_ms=500')
            ->assertStatus(200)
            ->assertJsonPath('data.threshold_ms', 500)
            ->assertJsonCount(1, 'data.items');
        $this->assertSame('req-slow-err', $slow->json('data.items.0.request_id'));

        $errs = $this->getJson('/api/v1/super-admin/infrastructure/error-logs')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items');
        $this->assertSame(500, $errs->json('data.items.0.status_code'));
    }

    public function test_custom_domain_validation_duplicate_and_delete(): void
    {
        $this->makeSuperAdmin();
        $tenant = $this->makeTenant();

        // Reserved domain blocked
        $this->postJson("/api/v1/super-admin/tenants/{$tenant->id}/domains", [
            'domain' => 'app.codebridges.cloud',
        ])->assertStatus(422);

        $created = $this->postJson("/api/v1/super-admin/tenants/{$tenant->id}/domains", [
            'domain' => 'portal.acme-example.test',
        ])->assertStatus(201)
            ->assertJsonPath('data.ssl_status', 'pending')
            ->assertJsonPath('data.is_verified', 0);

        $domainId = $created->json('data.id');

        // Duplicate blocked with 422
        $this->postJson("/api/v1/super-admin/tenants/{$tenant->id}/domains", [
            'domain' => 'portal.acme-example.test',
        ])->assertStatus(422);

        $this->getJson("/api/v1/super-admin/tenants/{$tenant->id}/domains")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->deleteJson("/api/v1/super-admin/tenants/{$tenant->id}/domains/{$domainId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('tenant_domains', ['id' => $domainId]);
    }
}
