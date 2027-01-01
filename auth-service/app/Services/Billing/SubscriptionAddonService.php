<?php

namespace App\Services\Billing;

use App\Http\Controllers\Security\AuditLogController;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\SubscriptionAddon;
use App\Models\Billing\SubscriptionBillingEvent;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Billing\SubscriptionPaymentItem;
use App\Models\Billing\TenantSubscriptionAddon;
use App\Models\Organization\Tenant;
use App\Services\ModuleEntitlementService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SubscriptionAddonService
{
    /**
     * Calculate active add-on extra units for a tenant (only active, unexpired add-ons
     * attached to an eligible parent subscription contribute).
     *
     * @param  array<int, int>  $eligibleSubscriptionIds
     * @return array{outlet: int, staff: int, register: int}
     */
    public function getActiveAddonBonuses(int $tenantId, array $eligibleSubscriptionIds, Carbon $now): array
    {
        $bonuses = ['outlet' => 0, 'staff' => 0, 'register' => 0];

        if (
            empty($eligibleSubscriptionIds)
            || ! Schema::hasTable('tenant_subscription_addons')
            || ! Schema::hasTable('subscription_addons')
        ) {
            return $bonuses;
        }

        $rows = DB::table('tenant_subscription_addons as tsa')
            ->join('subscription_addons as sa', 'sa.id', '=', 'tsa.subscription_addon_id')
            ->where('tsa.tenant_id', $tenantId)
            ->whereIn('tsa.tenant_subscription_id', $eligibleSubscriptionIds)
            ->where('tsa.status', 'active')
            ->where(fn ($q) => $q->whereNull('tsa.expires_at')->orWhere('tsa.expires_at', '>', $now))
            ->get(['sa.resource_type', 'sa.units_per_quantity', 'tsa.quantity']);

        foreach ($rows as $row) {
            $type = (string) $row->resource_type;
            if (array_key_exists($type, $bonuses)) {
                $bonuses[$type] += max(0, (int) $row->quantity * max(1, (int) $row->units_per_quantity));
            }
        }

        return $bonuses;
    }

    /**
     * Server-side price & proration preview for purchasing additional resources.
     *
     * @param  array<int, array{addon_id: int, quantity: int}>  $items
     * @return array<string, mixed>
     */
    public function previewAddons(Tenant $tenant, array $items): array
    {
        $now = now()->utc();
        $activeSub = $this->resolvePrimaryEligibleSubscription($tenant->id, $now);

        if (! $activeSub) {
            throw new \InvalidArgumentException('An active paid subscription is required before purchasing add-ons.');
        }

        $cycle = strtolower((string) ($activeSub->billing_cycle ?? 'monthly')) === 'annual' ? 'annual' : 'monthly';
        $startsAt = ! empty($activeSub->starts_at) ? Carbon::parse($activeSub->starts_at)->utc() : $now;
        $expiresAt = Carbon::parse($activeSub->expires_at)->utc();
        $totalSeconds = max(1, $startsAt->diffInSeconds($expiresAt, false));
        $remainingSeconds = max(0, $now->diffInSeconds($expiresAt, false));
        $prorationRatio = min(1.0, $remainingSeconds / $totalSeconds);

        $addonIds = collect($items)->pluck('addon_id')->unique()->values()->all();
        $catalog = SubscriptionAddon::query()
            ->whereIn('id', $addonIds)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $lineItems = [];
        $fullCycleCents = 0;
        $proratedTotalCents = 0;
        $currency = strtoupper((string) ($activeSub->currency ?? 'USD'));

        foreach ($items as $entry) {
            $addon = $catalog->get((int) $entry['addon_id']);
            if (! $addon) {
                throw new \InvalidArgumentException("Add-on #{$entry['addon_id']} is unavailable.");
            }
            $qty = max(1, (int) $entry['quantity']);
            $unitPrice = $cycle === 'annual' ? (float) $addon->annual_price : (float) $addon->monthly_price;
            $unitCents = (int) round($unitPrice * 100);
            $lineFullCents = $unitCents * $qty;
            $lineProratedCents = max(1, (int) round($lineFullCents * $prorationRatio));
            if ($lineFullCents === 0) {
                $lineProratedCents = 0;
            }

            $fullCycleCents += $lineFullCents;
            $proratedTotalCents += $lineProratedCents;
            $currency = strtoupper((string) ($addon->currency ?: $currency));

            $lineItems[] = [
                'addon_id' => $addon->id,
                'addon_uuid' => $addon->uuid,
                'code' => $addon->code,
                'name' => $addon->name,
                'resource_type' => $addon->resource_type,
                'units_per_quantity' => (int) $addon->units_per_quantity,
                'total_units' => $qty * (int) $addon->units_per_quantity,
                'quantity' => $qty,
                'unit_price' => round($unitCents / 100, 2),
                'full_cycle_subtotal' => round($lineFullCents / 100, 2),
                'prorated_subtotal' => round($lineProratedCents / 100, 2),
                'currency' => $currency,
            ];
        }

        $basePlanPrice = (float) ($activeSub->agreed_price ?? $activeSub->price ?? 0);

        return [
            'subscription_id' => (int) $activeSub->id,
            'subscription_uuid' => (string) $activeSub->uuid,
            'plan_name' => $activeSub->plan_name,
            'billing_cycle' => $cycle,
            'currency' => $currency,
            'proration_ratio' => round($prorationRatio, 4),
            'expires_at' => $expiresAt->toIso8601String(),
            'items' => $lineItems,
            'full_cycle_addons_total' => round($fullCycleCents / 100, 2),
            'amount_due_now' => round($proratedTotalCents / 100, 2),
            'current_plan_price' => round($basePlanPrice, 2),
            'next_renewal_total' => round($basePlanPrice + ($fullCycleCents / 100), 2),
        ];
    }

    /**
     * Initiate a server-verified pending add-on checkout (never changes limits until payment is verified).
     *
     * @param  array<int, array{addon_id: int, quantity: int}>  $items
     * @return array{payment: SubscriptionPayment, addons: array<int, TenantSubscriptionAddon>, preview: array<string, mixed>}
     */
    public function checkoutAddons(
        Tenant $tenant,
        array $items,
        PaymentProviderAccount $providerAccount,
        ?int $actorId = null,
        ?string $ip = null
    ): array {
        $paymentService = app(PlatformSubscriptionPaymentService::class);
        if (! $paymentService->allowsProvider($providerAccount)) {
            throw new \InvalidArgumentException('Selected payment provider account is unavailable.');
        }

        $now = now()->utc();

        $result = DB::transaction(function () use ($tenant, $items, $providerAccount, $actorId, $now) {
            DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->firstOrFail();

            $preview = $this->previewAddons($tenant, $items);

            $payment = SubscriptionPayment::create([
                'uuid' => (string) Str::uuid(),
                'tenant_subscription_id' => $preview['subscription_id'],
                'provider_account_id' => $providerAccount->id,
                'merchant_reference' => 'CB-ADDON-'.$tenant->id.'-'.Str::upper(Str::random(10)),
                'expected_amount' => $preview['amount_due_now'],
                'expected_currency' => $preview['currency'],
                'status' => 'pending',
                'expires_at' => $now->copy()->addMinutes(30),
            ]);

            $createdAddons = [];
            foreach ($preview['items'] as $line) {
                $tenantAddon = TenantSubscriptionAddon::create([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenant->id,
                    'tenant_subscription_id' => $preview['subscription_id'],
                    'subscription_addon_id' => $line['addon_id'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'total_amount' => $line['prorated_subtotal'],
                    'currency' => $line['currency'],
                    'billing_cycle' => $preview['billing_cycle'],
                    'status' => 'pending',
                    'auto_renew' => true,
                    'cancel_at_period_end' => false,
                    'starts_at' => $now,
                    'expires_at' => Carbon::parse($preview['expires_at'])->utc(),
                ]);

                SubscriptionPaymentItem::create([
                    'subscription_payment_id' => $payment->id,
                    'tenant_subscription_addon_id' => $tenantAddon->id,
                    'item_type' => 'addon',
                    'description' => sprintf('%s x%d (%s)', $line['name'], $line['quantity'], $preview['billing_cycle']),
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'total_amount' => $line['prorated_subtotal'],
                    'currency' => $line['currency'],
                    'created_at' => $now,
                ]);

                $createdAddons[] = $tenantAddon;
            }

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $preview['subscription_id'],
                'subscription_payment_id' => $payment->id,
                'event_type' => 'addon_checkout_initiated',
                'amount' => $payment->expected_amount,
                'currency' => $payment->expected_currency,
                'old_values' => null,
                'new_values' => [
                    'status' => 'pending',
                    'items_count' => count($createdAddons),
                    'billing_cycle' => $preview['billing_cycle'],
                ],
                'triggered_by' => $actorId,
                'created_at' => $now,
            ]);

            return [
                'payment' => $payment,
                'addons' => $createdAddons,
                'preview' => $preview,
            ];
        }, 3);

        try {
            if (class_exists(AuditLogController::class)) {
                AuditLogController::log(
                    'subscription_addon_checkout_initiated',
                    $actorId,
                    (int) $tenant->id,
                    'subscription_payment',
                    (string) $result['payment']->id,
                    ['amount' => (float) $result['payment']->expected_amount, 'items' => count($result['addons'])],
                    $ip
                );
            }
        } catch (\Throwable) {
            // Non-blocking audit
        }

        return $result;
    }

    /**
     * Activate pending add-ons linked to a verified payment and recalculate tenant quotas.
     */
    public function activateAddonsForPayment(SubscriptionPayment $payment, Carbon $now): int
    {
        if (! Schema::hasTable('subscription_payment_items') || ! Schema::hasTable('tenant_subscription_addons')) {
            return 0;
        }

        $addonIds = SubscriptionPaymentItem::query()
            ->where('subscription_payment_id', $payment->id)
            ->where('item_type', 'addon')
            ->whereNotNull('tenant_subscription_addon_id')
            ->pluck('tenant_subscription_addon_id')
            ->unique()
            ->values()
            ->all();

        if (empty($addonIds)) {
            return 0;
        }

        $updated = TenantSubscriptionAddon::query()
            ->whereIn('id', $addonIds)
            ->where('status', 'pending')
            ->update([
                'status' => 'active',
                'starts_at' => $now,
                'updated_at' => $now,
            ]);

        if ($updated > 0) {
            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $payment->tenant_subscription_id,
                'subscription_payment_id' => $payment->id,
                'event_type' => 'addon_activated',
                'amount' => $payment->paid_amount ?? $payment->expected_amount,
                'currency' => $payment->paid_currency ?? $payment->expected_currency,
                'old_values' => ['status' => 'pending'],
                'new_values' => ['status' => 'active', 'activated_count' => $updated],
                'created_at' => $now,
            ]);
        }

        return $updated;
    }

    /**
     * Schedule an active add-on for cancellation at the end of its billing period.
     */
    public function cancelAddon(Tenant $tenant, string $addonUuid, ?int $actorId = null): TenantSubscriptionAddon
    {
        $now = now()->utc();

        $addon = DB::transaction(function () use ($tenant, $addonUuid, $actorId, $now) {
            $record = TenantSubscriptionAddon::query()
                ->where('uuid', $addonUuid)
                ->where('tenant_id', $tenant->id)
                ->lockForUpdate()
                ->first();

            if (! $record) {
                throw new ModelNotFoundException('Subscription add-on not found for this organization.');
            }

            if ($record->status !== 'active') {
                throw new \InvalidArgumentException('Only active add-ons can be cancelled.');
            }

            if ($record->cancel_at_period_end) {
                return $record;
            }

            $record->update([
                'auto_renew' => false,
                'cancel_at_period_end' => true,
            ]);

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $record->tenant_subscription_id,
                'event_type' => 'addon_cancel_requested',
                'old_values' => ['cancel_at_period_end' => false],
                'new_values' => ['addon_uuid' => $record->uuid, 'cancel_at_period_end' => true],
                'triggered_by' => $actorId,
                'created_at' => $now,
            ]);

            return $record->fresh('addon');
        }, 3);

        return $addon;
    }

    private function resolvePrimaryEligibleSubscription(int $tenantId, Carbon $now): ?object
    {
        $subs = DB::table('tenant_subscriptions')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)
            ->orderByDesc('id')
            ->get();

        foreach ($subs as $sub) {
            if (ModuleEntitlementService::isPaidSubscriptionEligible($sub, $now)) {
                return $sub;
            }
        }

        return null;
    }
}
