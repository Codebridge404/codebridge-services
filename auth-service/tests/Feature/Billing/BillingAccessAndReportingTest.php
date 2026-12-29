<?php

namespace Tests\Feature\Billing;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BillingAccessAndReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashiers_cannot_read_the_administrative_billing_summary(): void
    {
        $cashier = User::factory()->inWorkspace()->create(['role' => 'cashier']);
        Sanctum::actingAs($cashier, ['*']);

        $this->getJson('/api/v1/billing/subscription')
            ->assertForbidden()
            ->assertJsonMissingPath('data.payments')
            ->assertJsonMissingPath('data.billing_events');
    }

    public function test_pos_only_sessions_cannot_read_billing_even_for_a_manager(): void
    {
        $manager = User::factory()->inWorkspace()->create(['role' => 'outlet_manager']);
        Sanctum::actingAs($manager, ['pos:access']);

        $this->getJson('/api/v1/billing/subscription')->assertForbidden();
    }

    public function test_invalid_checkout_is_rejected_before_creating_an_order(): void
    {
        Sanctum::actingAs(User::factory()->inWorkspace()->create(['role' => 'organization']), ['*']);

        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => 1,
            'billing_cycle' => 'weekly',
        ])->assertUnprocessable()->assertJsonValidationErrors(['billing_cycle', 'provider_account_id']);

        $this->assertDatabaseCount('subscription_payments', 0);
        $this->assertDatabaseCount('tenant_subscriptions', 0);
    }

    public function test_suspended_family_contract_no_longer_contributes_to_subscribers_or_revenue(): void
    {
        $tenant = Tenant::create([
            'name' => 'Test Cafe',
            'slug' => 'test-cafe',
            'status' => 'active',
            'client_tier' => 'business_runner',
        ]);
        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'slug' => 'family_business',
            'name' => 'Business Family',
            'plan_type' => 'family',
            'features_json' => json_encode(['tier_code' => 'business_runner']),
            'price' => 39,
        ]);
        $subscriptionId = DB::table('tenant_subscriptions')->insertGetId([
            'tenant_id' => $tenant->id,
            'plan_id' => $planId,
            'plan_type' => 'family',
            'plan_name' => 'family_business',
            'price' => 39,
            'status' => 'past_due',
            'starts_at' => now()->subDays(46),
            'expires_at' => now()->subDays(16),
            'grace_period_ends_at' => now()->subDays(2),
        ]);

        app(PlatformSubscriptionPaymentService::class)->reconcilePendingAndExpired();
        $this->assertDatabaseHas('tenant_subscriptions', ['id' => $subscriptionId, 'status' => 'suspended']);

        Sanctum::actingAs(User::factory()->create(['role' => 'super_admin']), ['*']);
        $this->getJson('/api/v1/super-admin/subscription-plans')
            ->assertOk()
            ->assertJson([
                'summary' => ['total_subscribers' => 0, 'estimated_mrr' => 0, 'estimated_arr' => 0],
                'data' => [['id' => $planId, 'activeTenantsCount' => 0]],
            ]);
    }
}
