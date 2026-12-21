<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: SuperAdmin-Platform - Feature & security tests for BE #7, #8, #14, #15, #20, #26, #27, #28, #39, #40, #41
 */

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Services\JwtService;
use App\Services\PasskeyService;
use App\Services\TenantDomainVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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

    private function stepUp(): self
    {
        $actor = auth('sanctum')->user();
        $grant = app(PasskeyService::class)->createReauthGrant($actor, 'user_default:'.$actor->id, 'platform_admin');

        return $this->withHeader('X-Grant-Token', $grant);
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

        $res = $this->stepUp()->postJson("/api/v1/super-admin/impersonate/{$tenant->id}", [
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
        $this->assertSame('viewer', $claims['role']);
        $this->assertSame([], $claims['permissions']);
        $this->assertSame(JwtService::SUPPORT_AUDIENCE, $claims['aud']);
        $this->assertDatabaseHas('user_sessions', ['uuid' => $claims['sid'], 'user_id' => $admin->id]);
        foreach ([$tenant, $this->makeTenant()] as $org) {
            DB::table('outlets')->insert(['tenant_id' => $org->id, 'uuid' => Str::uuid(), 'name' => $org->slug, 'code' => $org->slug]);
        }
        $this->withToken($token)->getJson('/api/v1/outlets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', $tenant->slug);
        $this->getJson('/api/v1/super-admin/tenants')->assertForbidden();
        $this->postJson('/api/v1/outlets')->assertForbidden();
        $this->getJson('/api/v1/departments?tenant_id=all')->assertForbidden();
        DB::table('user_sessions')->where('uuid', $claims['sid'])->update(['revoked_at' => now()]);
        $this->getJson('/api/v1/outlets')->assertUnauthorized();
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

        $this->stepUp()->putJson("/api/v1/super-admin/tenants/{$tenant->id}/trial", [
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

        $createRes = $this->stepUp()->postJson('/api/v1/super-admin/gateways', [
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
        $this->assertSame($rawWebhook, Crypt::decryptString($rawRow->webhook_secret_encrypted));
        $this->assertNull($rawRow->rsa_private_key_encrypted);
        $billing = app(PlatformSubscriptionPaymentService::class);
        $account = PaymentProviderAccount::find($id);
        $this->assertTrue($billing->verifyWebhookSignature($account, 'fixture', hash_hmac('sha256', 'fixture', $rawWebhook)));
        $this->assertFalse($billing->verifyWebhookSignature($account, 'fixture', hash_hmac('sha256', 'fixture', $rawKey)));
        foreach (['http://api.stripe.com', 'https://localhost', 'https://192.168.0.1', 'https://api.stripe.com@other.example.com'] as $invalid) {
            $this->stepUp()->putJson("/api/v1/super-admin/gateways/$id", ['api_base_url' => $invalid])->assertUnprocessable();
        }
        $this->putJson('/api/v1/super-admin/gateways', ['provider' => 'stripe'])->assertStatus(405);

        $this->getJson('/api/v1/super-admin/gateways')
            ->assertStatus(200)
            ->assertDontSee($rawKey)
            ->assertDontSee($rawWebhook);

        $this->stepUp()->putJson("/api/v1/super-admin/gateways/{$id}", [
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

        $trialEnd = now()->addDays(12)->startOfSecond();
        $priorId = DB::table('tenant_subscriptions')->insertGetId([
            'tenant_id' => $tenant->id, 'status' => 'trial', 'trial_ends_at' => $trialEnd,
        ]);
        $created = now()->subYear()->startOfSecond();
        DB::table('tenant_modules')->insert(['tenant_id' => $tenant->id, 'module_id' => 'pos-core',
            'is_active' => false, 'created_at' => $created]);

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

        $promo = DB::table('platform_promo_codes')->insertGetId(['uuid' => (string) Str::uuid(),
            'name' => 'Test', 'code' => 'RESERVE', 'discount_value' => 1, 'max_uses_per_tenant' => 2, 'times_used' => 2]);
        foreach ([$approveOrderId, $rejectOrderId] as $paymentId) {
            DB::table('platform_promo_redemptions')->insert(['uuid' => (string) Str::uuid(),
                'promo_code_id' => $promo, 'tenant_id' => $tenant->id, 'tenant_subscription_id' => $subId,
                'subscription_payment_id' => $paymentId, 'status' => 'reserved']);
        }

        $this->stepUp()->postJson("/api/v1/super-admin/platform/orders/{$approveOrderId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.payment.status', 'paid')
            ->assertJsonPath('data.subscription.status', 'active');

        $this->assertDatabaseHas('tenant_subscriptions', ['id' => $priorId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('tenant_subscriptions', ['id' => $subId, 'expires_at' => $trialEnd->copy()->addMonthNoOverflow()]);
        $this->assertDatabaseHas('tenant_modules', ['tenant_id' => $tenant->id, 'module_id' => 'pos-core', 'created_at' => $created]);
        $this->assertDatabaseHas('platform_promo_redemptions', ['subscription_payment_id' => $approveOrderId, 'status' => 'redeemed']);

        // Re-approving paid order must return 422
        $this->stepUp()->postJson("/api/v1/super-admin/platform/orders/{$approveOrderId}/approve")
            ->assertStatus(422);

        // Module synced
        $this->assertDatabaseHas('tenant_modules', [
            'tenant_id' => $tenant->id,
            'module_id' => 'pos-core',
            'is_active' => true,
        ]);

        // Reject pending order stores reason
        $this->stepUp()->postJson("/api/v1/super-admin/platform/orders/{$rejectOrderId}/reject", [
            'reason' => 'Receipt mismatch',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.notes', 'Receipt mismatch');

        $this->assertDatabaseHas('platform_promo_redemptions', ['subscription_payment_id' => $rejectOrderId, 'status' => 'released']);
        $this->assertDatabaseHas('platform_promo_codes', ['id' => $promo, 'times_used' => 1]);

        // Invoice HTML must escape script tags
        $invRes = $this->get("/api/v1/super-admin/platform/orders/{$approveOrderId}/invoice")
            ->assertStatus(200);
        $invRes->assertHeader('Content-Security-Policy');
        $this->assertStringContainsString('no-store', $invRes->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('<script>alert("xss")</script>', $invRes->getContent());
        $this->assertStringContainsString('&lt;script&gt;', $invRes->getContent());
    }

    public function test_feature_flags_crud_and_validation(): void
    {
        $this->makeSuperAdmin();

        $this->stepUp()->postJson('/api/v1/super-admin/feature-flags', [
            'key' => 'INVALID KEY!',
            'name' => 'Bad',
        ])->assertStatus(422);

        $created = $this->stepUp()->postJson('/api/v1/super-admin/feature-flags', [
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

        $this->stepUp()->putJson("/api/v1/super-admin/feature-flags/{$id}", [
            'is_enabled' => false,
            'rollout_pct' => 100,
        ])->assertStatus(200)
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.rollout_pct', 100);

        $this->stepUp()->deleteJson("/api/v1/super-admin/feature-flags/{$id}")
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

        $createRes = $this->stepUp()->postJson('/api/v1/super-admin/infrastructure/backups', [
            'service' => 'auth-service',
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'completed');

        $backupId = $createRes->json('data.id');
        $filePath = (string) $createRes->json('data.file_path');
        Storage::disk('local')->assertExists($filePath);

        $this->stepUp()->get("/api/v1/super-admin/infrastructure/backups/{$backupId}/download")
            ->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertDatabaseHas('audit_logs', ['action' => 'super_admin.backup_downloaded', 'tenant_id' => null]);
        Storage::disk('local')->put($filePath, 'damaged');
        $this->stepUp()->getJson("/api/v1/super-admin/infrastructure/backups/{$backupId}/download")->assertConflict();
        DB::table('platform_backup_runs')->where('id', $backupId)->update(['status' => 'failed']);
        $this->stepUp()->getJson("/api/v1/super-admin/infrastructure/backups/{$backupId}/download")->assertConflict();

        $exportRes = $this->stepUp()->postJson("/api/v1/super-admin/tenants/{$tenant->id}/export")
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
        $this->stepUp()->postJson("/api/v1/super-admin/tenants/{$tenant->id}/domains", [
            'domain' => 'app.codebridges.cloud',
        ])->assertStatus(422);

        $created = $this->stepUp()->postJson("/api/v1/super-admin/tenants/{$tenant->id}/domains", [
            'domain' => 'portal.acme-example.com',
        ])->assertStatus(201)
            ->assertJsonPath('data.ssl_status', 'pending')
            ->assertJsonPath('data.is_verified', 0);

        $domainId = $created->json('data.id');

        $verifier = new TenantDomainVerifier;
        $this->assertFalse($verifier->validAnswers([], ['proof'], 'proof'));
        $this->assertFalse($verifier->validAnswers(['8.8.8.8', '::1'], ['proof'], 'proof'));
        $this->assertFalse($verifier->validAnswers(['10.0.0.1'], ['proof'], 'proof'));
        $this->assertFalse($verifier->validAnswers(['8.8.8.8'], ['proof-too-long'], 'proof'));
        $this->assertTrue($verifier->validAnswers(['8.8.8.8'], ['proof'], 'proof'));
        $dns = $this->mock(TenantDomainVerifier::class);
        $dns->shouldReceive('matches')->twice()->andReturn(false, true);
        $verify = "/api/v1/super-admin/tenants/{$tenant->id}/domains/$domainId/verify-dns";
        $this->stepUp()->postJson($verify)->assertUnprocessable()->assertJsonPath('success', false);
        DB::table('tenant_domains')->where('id', $domainId)->update(['ssl_status' => 'active']);
        $this->stepUp()->postJson($verify)->assertOk()->assertJsonPath('data.ssl_status', 'active');
        foreach (['-bad.example.com', 'bad-.example.com', 'dev.internal'] as $invalid) {
            $this->stepUp()->postJson("/api/v1/super-admin/tenants/{$tenant->id}/domains", ['domain' => $invalid])->assertUnprocessable();
        }

        // Duplicate blocked with 422
        $this->stepUp()->postJson("/api/v1/super-admin/tenants/{$tenant->id}/domains", [
            'domain' => 'portal.acme-example.com',
        ])->assertStatus(422);

        $this->getJson("/api/v1/super-admin/tenants/{$tenant->id}/domains")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->stepUp()->deleteJson("/api/v1/super-admin/tenants/{$tenant->id}/domains/{$domainId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('tenant_domains', ['id' => $domainId]);
    }

    public function test_one_time_platform_grant_and_trial_selection(): void
    {
        $this->makeSuperAdmin();
        $tenant = $this->makeTenant(['status' => 'suspended']);
        $url = "/api/v1/super-admin/tenants/$tenant->id/trial";
        $payload = ['days' => 14, 'reason' => 'Extend trial for review'];
        $this->putJson($url, $payload)->assertForbidden();
        $this->stepUp()->putJson($url, ['trial_ends_at' => now()->addDays(181)->toIso8601String(), 'reason' => 'Requested trial'])->assertUnprocessable();
        $this->putJson($url, $payload)->assertForbidden();
        $id = DB::table('tenant_subscriptions')->insertGetId(['tenant_id' => $tenant->id, 'status' => 'suspended']);
        DB::table('tenant_subscriptions')->insert(['tenant_id' => $tenant->id, 'status' => 'pending']);
        $this->stepUp()->putJson($url, $payload)->assertOk()->assertJsonPath('data.subscription.id', $id);
        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'status' => 'trial']);
        $this->getJson('/api/v1/super-admin/analytics/tenant-health')->assertJsonPath('data.items.0.subscription_status', 'trial');
    }

    public function test_revenue_separates_currency_and_excludes_switches_trials_and_unknown_cycles(): void
    {
        $this->makeSuperAdmin();
        $org = $this->makeTenant();
        foreach ([['USD', 'monthly', 25], ['KHR', 'yearly', 120000], ['USD', 'unknown', 900]] as [$code, $cycle, $price]) {
            DB::table('tenant_subscriptions')->insert(['tenant_id' => $code === 'KHR' ? $org->id : $this->makeTenant()->id,
                'status' => 'active', 'currency' => $code, 'price' => $price, 'billing_cycle' => $cycle]);
        }
        DB::table('tenant_subscriptions')->insert(['tenant_id' => $org->id, 'price' => 10, 'status' => 'cancelled', 'cancelled_at' => now()]);
        DB::table('tenant_subscriptions')->insert(['tenant_id' => $this->makeTenant()->id, 'price' => 10, 'status' => 'expired', 'trial_ends_at' => now(), 'updated_at' => now()]);
        $this->getJson('/api/v1/super-admin/analytics/revenue')->assertOk()->assertJsonPath('data.mrr', 25)
            ->assertJsonPath('data.by_currency.KHR.mrr', 10000)->assertJsonPath('data.churned_subscribers', 0)
            ->assertJsonPath('data.unknown_billing_cycles', 1);
    }

    // Isolate the encryption round trip from the full suite's accumulated framework state.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_archives_include_all_subscriptions_past_both_previous_limits(): void
    {
        Storage::fake('local');
        $this->makeSuperAdmin();
        $tenant = $this->makeTenant();
        foreach (array_chunk(range(1, 5001), 200) as $chunk) {
            DB::table('tenant_subscriptions')->insert(array_fill(0, count($chunk), [
                'tenant_id' => $tenant->id, 'status' => 'expired',
            ]));
        }
        $backup = $this->stepUp()->postJson('/api/v1/super-admin/infrastructure/backups')->assertCreated();
        $export = $this->stepUp()->postJson("/api/v1/super-admin/tenants/{$tenant->id}/export")->assertCreated();
        $ids = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->orderBy('id')->pluck('id')->all();
        foreach ([$backup, $export] as $response) {
            $payload = Crypt::decryptString(Storage::disk('local')->get($response->json('data.file_path')));
            $snapshot = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $rows = ($snapshot['tables'] ?? $snapshot)['tenant_subscriptions'];
            $this->assertSame($ids, array_column($rows, 'id'));
            unset($payload, $snapshot, $rows);
        }
    }

    public function test_failed_archive_writes_are_not_reported_as_complete(): void
    {
        $this->makeSuperAdmin();
        $tenant = $this->makeTenant();
        Storage::shouldReceive('disk')->with('local')->andReturnSelf();
        Storage::shouldReceive('put')->twice()->andReturn(false);
        $this->stepUp()->postJson("/api/v1/super-admin/tenants/$tenant->id/export")->assertStatus(500);
        $this->assertDatabaseHas('tenant_data_exports', ['tenant_id' => $tenant->id, 'status' => 'failed', 'completed_at' => null]);
        $this->stepUp()->postJson('/api/v1/super-admin/infrastructure/backups')->assertStatus(500);
        $this->assertDatabaseHas('platform_backup_runs', ['status' => 'failed', 'file_path' => null]);
    }
}
