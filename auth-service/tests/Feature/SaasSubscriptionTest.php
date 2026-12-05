<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - Feature & Service Tests
 */

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use App\Models\Subscription\SaasSubscription;
use App\Services\Subscription\RenewalDateEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SaasSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_renewal_date_engine_normalizes_month_end_dates(): void
    {
        $engine = new RenewalDateEngine;

        $feb = $engine->calculateNextDate('2026-01-31', 'monthly', 31);
        $this->assertSame('2026-02-28', $feb->toDateString());

        $mar = $engine->calculateNextDate($feb, 'monthly', 31);
        $this->assertSame('2026-03-31', $mar->toDateString());

        $annual = $engine->calculateNextDate('2024-02-29', 'annual', 29);
        $this->assertSame('2025-02-28', $annual->toDateString());
    }

    public function test_tenant_can_crud_subscriptions_by_id_and_uuid_with_isolation(): void
    {
        $tenantA = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Tenant Alpha',
            'slug' => 'tenant-alpha',
            'status' => 'active',
        ]);

        $tenantB = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Tenant Beta',
            'slug' => 'tenant-beta',
            'status' => 'active',
        ]);

        $userA = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA->id,
            'name' => 'Owner Alpha',
            'email' => 'alpha@example.com',
            'password' => bcrypt('password'),
            'role' => 'organization',
            'is_active' => true,
        ]);

        Sanctum::actingAs($userA);

        $createRes = $this->postJson('/api/v1/subscriptions', [
            'name' => 'Figma',
            'vendor_domain' => 'figma.com',
            'category' => 'Design',
            'amount' => 45.00,
            'currency' => 'USD',
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'seats_purchased' => 3,
            'seats_assigned' => 2,
        ]);

        $createRes->assertCreated()->assertJsonPath('data.name', 'Figma');
        $uuid = $createRes->json('data.uuid');

        // Update via UUID
        $this->putJson("/api/v1/subscriptions/{$uuid}", [
            'amount' => 60.00,
        ])->assertOk()->assertJsonPath('data.amount', 60);

        // Cross-tenant isolation check
        $otherSub = SaasSubscription::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Slack',
            'category' => 'Communication',
            'amount' => 100,
            'currency' => 'USD',
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_renewal_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        $this->getJson("/api/v1/subscriptions/{$otherSub->uuid}")->assertNotFound();

        // Delete via UUID
        $this->deleteJson("/api/v1/subscriptions/{$uuid}")->assertOk();
    }

    public function test_phase2_insights_price_hike_splits_budgets_ics_and_attachments(): void
    {
        Storage::fake('local');

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Phase2 Tenant',
            'slug' => 'phase2-tenant',
            'status' => 'active',
        ]);

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Admin User',
            'email' => 'phase2@example.com',
            'password' => bcrypt('password'),
            'role' => 'organization',
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        // Create two Design tools (duplicate category) and one ghost tool (rating 2)
        $sub1 = $this->postJson('/api/v1/subscriptions', [
            'name' => 'Figma',
            'category' => 'Design',
            'amount' => 50,
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'seats_purchased' => 5,
            'seats_assigned' => 2,
            'rating' => 5,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/subscriptions', [
            'name' => 'Canva',
            'category' => 'Design',
            'amount' => 30,
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'rating' => 2,
        ])->assertCreated();

        // Trigger price hike
        $this->putJson("/api/v1/subscriptions/{$sub1['uuid']}", [
            'amount' => 60,
        ])->assertOk();

        $this->getJson("/api/v1/subscriptions/{$sub1['uuid']}/price-history")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // Insights check
        $insights = $this->getJson('/api/v1/subscriptions/insights')->assertOk()->json('data');
        $this->assertCount(1, $insights['duplicates']);
        $this->assertCount(1, $insights['ghost_software']);
        $this->assertCount(1, $insights['price_hikes']);
        $this->assertGreaterThan(0, $insights['total_potential_annual_savings']);

        // Cost splits validation & save
        $this->postJson("/api/v1/subscriptions/{$sub1['uuid']}/splits", [
            'splits' => [
                ['target_type' => 'department', 'target_name' => 'Design', 'split_percentage' => 50],
            ],
        ])->assertStatus(422);

        $this->postJson("/api/v1/subscriptions/{$sub1['uuid']}/splits", [
            'splits' => [
                ['target_type' => 'department', 'target_name' => 'Design', 'split_percentage' => 60],
                ['target_type' => 'outlet', 'target_name' => 'HQ Branch', 'split_percentage' => 40],
            ],
        ])->assertOk()->assertJsonCount(2, 'data');

        // Budget threshold (spend is 60+30 = 90; budget 100 -> 90% = warning_80)
        $this->postJson('/api/v1/subscriptions/budgets', [
            'budget_amount' => 100,
            'period' => 'monthly',
            'warning_threshold_pct' => 80,
        ])->assertCreated();

        $this->getJson('/api/v1/subscriptions/budgets')
            ->assertOk()
            ->assertJsonPath('data.0.threshold_status', 'warning_80');

        // ICS feed & CSV export
        $this->get('/api/v1/subscriptions/calendar/feed.ics')
            ->assertOk()
            ->assertSee('BEGIN:VCALENDAR')
            ->assertSee('Figma Renewal');

        $this->get('/api/v1/subscriptions/export/csv')
            ->assertOk()
            ->assertSee('Name,Domain,Category');

        // Attachment upload & delete
        $file = UploadedFile::fake()->create('contract.pdf', 200, 'application/pdf');
        $attachRes = $this->post("/api/v1/subscriptions/{$sub1['uuid']}/attachments", [
            'file' => $file,
            'document_type' => 'contract',
        ])->assertCreated();

        $attachUuid = $attachRes->json('data.uuid');
        $this->deleteJson("/api/v1/subscriptions/{$sub1['uuid']}/attachments/{$attachUuid}")->assertOk();
    }

    public function test_phase3_to_5_operations_and_enterprise_endpoints(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Enterprise Tenant',
            'slug' => 'enterprise-tenant',
            'client_tier' => 'enterprise_org',
            'status' => 'active',
        ]);

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Enterprise Admin',
            'email' => 'ent@example.com',
            'password' => bcrypt('password'),
            'role' => 'organization',
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        // Phase 3: CSV import + rollback + FX + KHQR
        $impRes = $this->postJson('/api/v1/subscriptions/import/csv', [
            'file_name' => 'visa.csv',
            'rows' => [
                ['name' => 'Notion', 'amount' => 15, 'billing_interval' => 'monthly'],
                ['name' => 'Notion', 'amount' => 15, 'billing_interval' => 'monthly'], // duplicate skipped
            ],
        ])->assertCreated()->assertJsonPath('data.imported_count', 1)->assertJsonPath('data.skipped_duplicate_count', 1);

        $batchUuid = $impRes->json('data.batch_uuid');
        $this->postJson("/api/v1/subscriptions/import/{$batchUuid}/rollback")->assertOk();

        $this->getJson('/api/v1/subscriptions/exchange-rates')->assertOk();

        $sub = $this->postJson('/api/v1/subscriptions', [
            'name' => 'Slack',
            'category' => 'Communication',
            'amount' => 25,
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/subscriptions/payments/khqr-match', [
            'subscription_id' => $sub['uuid'],
            'khqr_md5' => 'abc123md5hash',
            'paid_amount' => 25,
            'currency' => 'USD',
        ])->assertCreated();

        // Phase 4: Webhooks, Notice Milestones, Quota
        $this->postJson('/api/v1/subscriptions/webhooks', [
            'name' => 'Telegram Ops',
            'channel' => 'telegram',
            'endpoint_url' => 'https://example.com/webhook',
        ])->assertCreated();

        $this->postJson("/api/v1/subscriptions/{$sub['uuid']}/notice-milestones", [
            'notice_days_before' => 15,
        ])->assertCreated();

        $this->getJson('/api/v1/subscriptions/quota-status')
            ->assertOk()
            ->assertJsonPath('data.is_free_forever', false);

        // Phase 5: OCR, Shadow IT, Benchmarks, Virtual Card, Compliance, Procurement, Intercompany, Co-Terming, Tax, Scenarios
        $pdf = UploadedFile::fake()->create('slack-invoice.pdf', 100, 'application/pdf');
        $this->post('/api/v1/subscriptions/ocr/invoice-extract', ['file' => $pdf])->assertOk();

        $shadow = $this->postJson('/api/v1/subscriptions/shadow-it/resolve', [
            'action' => 'report',
            'tool_name' => 'Rogue AI',
            'monthly_estimated_spend' => 20,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/subscriptions/shadow-it/resolve', [
            'action' => 'deprovision',
            'uuid' => $shadow['uuid'],
        ])->assertOk();

        $this->getJson('/api/v1/subscriptions/benchmarks/Communication')->assertOk();

        $card = $this->postJson('/api/v1/subscriptions/payments/virtual-card', [
            'vendor_name' => 'Slack',
            'monthly_cap' => 100,
        ])->assertCreated()->json('data');

        $this->patchJson("/api/v1/subscriptions/payments/virtual-card/{$card['uuid']}/toggle")
            ->assertOk()
            ->assertJsonPath('status', 'frozen');

        $this->postJson('/api/v1/subscriptions/vendors/compliance', [
            'vendor_name' => 'Slack',
            'soc2_valid' => true,
            'dpa_signed' => true,
        ])->assertCreated();

        $proc = $this->postJson('/api/v1/subscriptions/procurement/requests', [
            'tool_name' => 'Linear',
            'estimated_monthly_cost' => 80,
        ])->assertCreated()->json('data');

        $this->putJson("/api/v1/subscriptions/procurement/{$proc['uuid']}/approve")
            ->assertOk()
            ->assertJsonPath('stage', 'it_security');

        $this->postJson('/api/v1/subscriptions/billing/intercompany-recharge', [
            'source_entity' => 'CodeBridges HQ',
            'target_entity' => 'CodeBridges Retail',
            'amount' => 120,
        ])->assertCreated();

        $this->getJson('/api/v1/subscriptions/contracts/co-terming')->assertOk();

        $this->postJson('/api/v1/subscriptions/tax/calculate', [
            'vendor_name' => 'Figma',
            'gross_amount' => 100,
            'is_offshore' => true,
        ])->assertCreated()->assertJsonPath('data.vat_amount', 10)->assertJsonPath('data.wht_amount', 14);

        $this->getJson('/api/v1/subscriptions/forecast/annual?headcount_growth_pct=20')->assertOk();
    }

    public function test_shared_exchange_rate_sync_requires_platform_super_admin_and_audits_changes(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'FX Test Tenant',
            'slug' => 'fx-test-' . Str::random(6),
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin', 'is_active' => true]);

        $today = now()->toDateString();
        DB::table('currency_exchange_rates')->insert([
            'base_currency' => 'USD',
            'target_currency' => 'KHR',
            'rate' => 4100.000000,
            'effective_date' => $today,
            'source' => 'nbc_reference',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Prime shared cache
        Sanctum::actingAs($admin, ['*']);
        $this->getJson('/api/v1/subscriptions/exchange-rates')->assertOk();
        $this->assertTrue(Cache::has('saas_sub:fx_rates:USD'));

        // 1. Ordinary workspace member gets 403, DB & cache unchanged
        $member = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'employee', 'is_active' => true]);
        Sanctum::actingAs($member, ['*']);
        $this->postJson('/api/v1/subscriptions/exchange-rates/sync', [
            'target_currency' => 'KHR',
            'rate' => 9999,
        ])->assertStatus(403);
        $this->assertEquals(4100.0, (float) DB::table('currency_exchange_rates')->where('target_currency', 'KHR')->value('rate'));
        $this->assertTrue(Cache::has('saas_sub:fx_rates:USD'));

        // 2. Tenant admin gets 403, DB & cache unchanged
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/v1/subscriptions/exchange-rates/sync', [
            'target_currency' => 'KHR',
            'rate' => 8888,
        ])->assertStatus(403);
        $this->assertEquals(4100.0, (float) DB::table('currency_exchange_rates')->where('target_currency', 'KHR')->value('rate'));
        $this->assertTrue(Cache::has('saas_sub:fx_rates:USD'));

        // 3. Platform super_admin succeeds and records audit log with old/new values
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        Sanctum::actingAs($superAdmin, ['*']);
        $this->postJson('/api/v1/subscriptions/exchange-rates/sync', [
            'target_currency' => 'KHR',
            'rate' => 4050.5,
        ])->assertOk();

        $this->assertEquals(4050.5, (float) DB::table('currency_exchange_rates')->where('target_currency', 'KHR')->value('rate'));
        $audit = DB::table('audit_logs')
            ->where('action', 'subscription.exchange_rate_updated')
            ->where('user_id', $superAdmin->id)
            ->first();
        $this->assertNotNull($audit);
        $meta = json_decode((string) ($audit->payload ?? $audit->details ?? '{}'), true);
        $this->assertEquals(4100.0, (float) ($meta['old_rate'] ?? 0));
        $this->assertEquals(4050.5, (float) ($meta['new_rate'] ?? 0));
    }
}
