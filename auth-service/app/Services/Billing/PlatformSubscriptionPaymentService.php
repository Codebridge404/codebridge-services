<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: End-to-End Platform Subscription Checkout & Billing Flow
 */

namespace App\Services\Billing;

use App\Http\Controllers\Security\AuditLogController;
use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\PlatformPromoCode;
use App\Models\Billing\PlatformPromoRedemption;
use App\Models\Billing\SubscriptionBillingEvent;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Billing\SubscriptionPaymentWebhookEvent;
use App\Models\Billing\SubscriptionRefundRequest;
use App\Models\Organization\Tenant;
use App\Services\ModuleEntitlementService;
use App\Services\NotificationInboxService;
use App\Services\SharedSecurityStateService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformSubscriptionPaymentService
{
    /**
     * Allowed tenant subscription lifecycle state transitions.
     *
     * @var array<string, array<int, string>>
     */
    public const ALLOWED_TRANSITIONS = [
        'pending' => ['active', 'expired', 'cancelled'],
        'trial' => ['active', 'past_due', 'expired', 'cancelled'],
        'active' => ['past_due', 'suspended', 'expired', 'cancelled'],
        'past_due' => ['active', 'suspended', 'expired', 'cancelled'],
        'suspended' => ['active', 'expired', 'cancelled'],
        'expired' => ['active', 'cancelled'],
        'cancelled' => ['active'],
    ];

    public static function canTransition(string $from, string $to): bool
    {
        if ($from === $to) {
            return true;
        }

        return in_array($to, self::ALLOWED_TRANSITIONS[$from] ?? [], true);
    }

    public function allowsProvider(PaymentProviderAccount $account): bool
    {
        return $account->is_active && (strtolower((string) $account->provider) !== 'simulated'
            || ($account->environment === 'sandbox' && $this->allowsSimulation()));
    }

    public function allowsSimulation(): bool
    {
        return app()->environment(['local', 'testing', 'staging', 'demo']) && config('billing.allow_simulated_provider');
    }

    public function paymentEventFields(array $payload): array
    {
        return array_filter(Arr::only($payload, [
            'event_id', 'event_type', 'merchant_id', 'merchant_reference', 'tran_id',
            'status', 'paid_amount', 'paid_currency', 'bank_ref',
        ]), fn ($value) => is_scalar($value));
    }

    /**
     * Verify HMAC-SHA256 webhook signature against the decrypted provider API key.
     */
    public function verifyWebhookSignature(PaymentProviderAccount $account, string $rawPayload, ?string $signature): bool
    {
        if (! $this->allowsProvider($account) || ! $signature || trim($signature) === '') {
            return false;
        }

        try {
            $secret = Crypt::decryptString($account->webhook_secret_encrypted ?? $account->api_key_encrypted);
        } catch (\Throwable) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawPayload, $secret);
        $normalized = str_starts_with($signature, 'sha256=') ? substr($signature, 7) : $signature;

        return hash_equals($expected, strtolower(trim($normalized)));
    }

    /**
     * Create a pending platform subscription checkout using server-authoritative plan pricing & entitlements.
     * Pending payments NEVER activate the tenant subscription.
     *
     * @return array{tenant_subscription_id: int, payment: SubscriptionPayment}
     */
    public function initiateCheckout(
        Tenant $tenant,
        int $planId,
        PaymentProviderAccount $providerAccount,
        ?int $actorId = null,
        ?string $promoCode = null,
        ?string $billingCycle = null,
        ?string $moduleId = null,
        bool $scheduleAfterExisting = false
    ): array {
        $plan = DB::table('subscription_plans')
            ->where('id', $planId)
            ->where('is_active', true)
            ->first();

        if (! $plan) {
            throw new \InvalidArgumentException('Selected subscription plan is not available.');
        }

        if (! $this->allowsProvider($providerAccount)) {
            throw new \InvalidArgumentException('Selected payment provider account is unavailable.');
        }

        $planType = in_array($plan->plan_type ?? null, ['module', 'family'], true)
            ? (string) $plan->plan_type
            : null;

        $planModules = DB::table('subscription_plan_modules')
            ->where('plan_id', $plan->id)
            ->pluck('module_id')
            ->map(fn ($id) => strtolower((string) $id))
            ->values()
            ->all();

        $selectedModule = null;
        if ($planType === 'module') {
            $normalizedModule = $moduleId !== null && trim($moduleId) !== ''
                ? strtolower(trim($moduleId))
                : (count($planModules) === 1 ? $planModules[0] : null);

            if ($normalizedModule === null || ! in_array($normalizedModule, $planModules, true)) {
                throw new \InvalidArgumentException('A valid module_id from the plan catalog is required for individual module plans.');
            }

            $moduleRow = DB::table('platform_modules')
                ->where('id', $normalizedModule)
                ->where('is_active', true)
                ->first();

            if (! $moduleRow || (bool) $moduleRow->is_core) {
                throw new \InvalidArgumentException('Selected module is unavailable or is a core platform module.');
            }

            $selectedModule = $normalizedModule;
        }

        $resolvedCycle = in_array($billingCycle, ['monthly', 'annual'], true)
            ? $billingCycle
            : (string) ($plan->billing_cycle ?? 'monthly');

        return DB::transaction(function () use (
            $tenant,
            $plan,
            $planType,
            $planModules,
            $selectedModule,
            $scheduleAfterExisting,
            $providerAccount,
            $actorId,
            $promoCode,
            $resolvedCycle
        ) {
            $features = json_decode((string) ($plan->features_json ?? ''), true) ?: [];
            $monthlyPrice = (float) ($plan->price ?? 0);
            $effectiveBasePrice = $resolvedCycle === 'annual'
                ? (float) ($features['price_annual'] ?? ($monthlyPrice * 10))
                : $monthlyPrice;
            $basePriceCents = (int) round($effectiveBasePrice * 100);
            $planCurrency = strtoupper((string) ($plan->currency ?? 'USD'));
            $discountCents = 0;
            $normalizedCode = strtoupper(trim((string) $promoCode));
            $promo = $normalizedCode === '' ? null : PlatformPromoCode::where('code', $normalizedCode)->lockForUpdate()->first();

            // Serialize checkouts even when no subscription exists yet. Take this lock
            // before the first non-locking read establishes the transaction snapshot.
            if ($planType !== null) {
                DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->firstOrFail();
            }
            $now = now()->utc();

            if ($normalizedCode !== '') {
                if (! $promo || ! $promo->is_active) {
                    throw new \InvalidArgumentException('Promo code is invalid or inactive.');
                }
                if ($promo->starts_at && $promo->starts_at->isFuture()) {
                    throw new \InvalidArgumentException('Promo code is not active yet.');
                }
                if ($promo->expires_at && $promo->expires_at->isPast()) {
                    throw new \InvalidArgumentException('Promo code has expired.');
                }
                if (! empty($promo->eligible_plan_ids) && ! in_array((int) $plan->id, array_map('intval', $promo->eligible_plan_ids), true)) {
                    throw new \InvalidArgumentException('Promo code is not eligible for the selected plan.');
                }
                if ($promo->max_total_uses !== null && $promo->times_used >= $promo->max_total_uses) {
                    throw new \InvalidArgumentException('Promo code usage limit has been reached.');
                }

                $tenantUsedCount = PlatformPromoRedemption::where('promo_code_id', $promo->id)
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('status', ['reserved', 'redeemed'])
                    ->count();

                if ($tenantUsedCount >= $promo->max_uses_per_tenant) {
                    throw new \InvalidArgumentException('Tenant promo code usage limit has been reached.');
                }

                if (! $promo->applies_to_renewals) {
                    $hasPriorSub = DB::table('tenant_subscriptions')
                        ->where('tenant_id', $tenant->id)
                        ->where(function ($query) {
                            $query->whereIn('status', ['active', 'past_due', 'suspended'])
                                ->orWhereExists(SubscriptionPayment::query()->selectRaw('1')
                                    ->whereColumn('subscription_payments.tenant_subscription_id', 'tenant_subscriptions.id')
                                    ->whereNotNull('applied_at'));
                        })->exists();
                    if ($hasPriorSub) {
                        throw new \InvalidArgumentException('Promo code applies only to first-time subscriptions.');
                    }
                }

                if ($promo->discount_type === 'percentage') {
                    $discountCents = (int) round($basePriceCents * ((float) $promo->discount_value / 100));
                } else {
                    if (strtoupper((string) $promo->currency) !== $planCurrency) {
                        throw new \InvalidArgumentException('Promo code currency does not match plan currency.');
                    }
                    $discountCents = (int) round(((float) $promo->discount_value) * 100);
                }
                $discountCents = max(0, min($basePriceCents, $discountCents));
            }

            $finalPrice = round(max(0, $basePriceCents - $discountCents) / 100, 2);
            $discountAmount = round($discountCents / 100, 2);
            $prorationCreditAmount = 0.0;
            $changeType = 'new';
            $scheduledDowngradeStart = null;
            $prorationNotes = null;

            $subId = null;

            if ($planType === 'module' && $selectedModule !== null) {
                // Block duplicate individual module sale while an eligible Family subscription covers it
                $familySubs = DB::table('tenant_subscriptions')
                    ->where('tenant_id', $tenant->id)
                    ->where('plan_type', 'family')
                    ->whereIn('status', ['active', 'past_due'])
                    ->get(['status', 'starts_at', 'expires_at', 'grace_period_ends_at']);

                foreach ($familySubs as $familySub) {
                    if (ModuleEntitlementService::isPaidSubscriptionEligible($familySub, $now)) {
                        throw new \InvalidArgumentException('This module is already covered by an active Family subscription.');
                    }
                }

                // Prevent duplicate open pending payments for the same tenant & module (both initial checkout and renewals)
                $hasPendingDuplicate = DB::table('tenant_subscriptions as ts')
                    ->join('subscription_entitlements as se', 'se.tenant_subscription_id', '=', 'ts.id')
                    ->join('subscription_payments as sp', 'sp.tenant_subscription_id', '=', 'ts.id')
                    ->where('ts.tenant_id', $tenant->id)
                    ->where('ts.plan_type', 'module')
                    ->whereIn('ts.status', ['pending', 'active', 'past_due', 'suspended'])
                    ->where('se.module_id', $selectedModule)
                    ->where('sp.status', 'pending')
                    ->where(fn ($q) => $q->whereNull('sp.expires_at')->orWhere('sp.expires_at', '>', $now))
                    ->exists();

                if ($hasPendingDuplicate) {
                    throw new \InvalidArgumentException('A pending checkout already exists for this module.');
                }

                // Renew/reactivate existing individual subscription for this module when plan_id & billing_cycle match
                $selectCols = ['ts.id', 'ts.plan_id', 'ts.billing_cycle'];
                if (Schema::hasColumn('tenant_subscriptions', 'cancel_at_period_end')) {
                    $selectCols[] = 'ts.cancel_at_period_end';
                }
                $existingModuleSub = DB::table('tenant_subscriptions as ts')
                    ->join('subscription_entitlements as se', 'se.tenant_subscription_id', '=', 'ts.id')
                    ->where('ts.tenant_id', $tenant->id)
                    ->where('ts.plan_type', 'module')
                    ->where('se.module_id', $selectedModule)
                    ->whereIn('ts.status', ['active', 'past_due', 'suspended'])
                    ->orderByDesc('ts.id')
                    ->select($selectCols)
                    ->first();

                if (
                    $existingModuleSub
                    && (int) $existingModuleSub->plan_id === (int) $plan->id
                    && strtolower((string) $existingModuleSub->billing_cycle) === strtolower($resolvedCycle)
                ) {
                    if ((bool) ($existingModuleSub->cancel_at_period_end ?? false)) {
                        throw new \InvalidArgumentException('This subscription is scheduled for cancellation. Please undo cancellation before renewing.');
                    }
                    $subId = (int) $existingModuleSub->id;
                    $changeType = 'renewal';
                }
            } elseif ($planType === 'family') {
                $hasPendingFamilyPayment = DB::table('tenant_subscriptions as ts')
                    ->join('subscription_payments as sp', 'sp.tenant_subscription_id', '=', 'ts.id')
                    ->where('ts.tenant_id', $tenant->id)
                    ->where('ts.plan_type', 'family')
                    ->whereIn('ts.status', ['pending', 'active', 'past_due', 'suspended'])
                    ->where('sp.status', 'pending')
                    ->where(fn ($q) => $q->whereNull('sp.expires_at')->orWhere('sp.expires_at', '>', $now))
                    ->exists();

                if ($hasPendingFamilyPayment) {
                    throw new \InvalidArgumentException('A pending checkout already exists for this Family subscription.');
                }

                $existingFamilySub = DB::table('tenant_subscriptions')
                    ->where('tenant_id', $tenant->id)
                    ->where('plan_type', 'family')
                    ->whereIn('status', ['active', 'past_due', 'suspended'])
                    ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                    ->orderByDesc('id')
                    ->first();

                if (
                    $existingFamilySub
                    && (int) $existingFamilySub->plan_id === (int) $plan->id
                    && strtolower((string) $existingFamilySub->billing_cycle) === strtolower($resolvedCycle)
                ) {
                    if ((bool) ($existingFamilySub->cancel_at_period_end ?? false)) {
                        throw new \InvalidArgumentException('This subscription is scheduled for cancellation. Please undo cancellation before renewing.');
                    }
                    $subId = (int) $existingFamilySub->id;
                    $changeType = 'renewal';
                } elseif (
                    $existingFamilySub
                    && $existingFamilySub->status === 'active'
                    && ! empty($existingFamilySub->expires_at)
                    && Carbon::parse($existingFamilySub->expires_at)->utc()->gt($now)
                ) {
                    $transition = $this->evaluateFamilyTransition(
                        $existingFamilySub,
                        $plan,
                        $resolvedCycle,
                        max(0, $basePriceCents - $discountCents),
                        $planCurrency,
                        $now
                    );

                    $changeType = $transition['change_type'];
                    if ($changeType === 'upgrade') {
                        $prorationCreditCents = $transition['proration_credit_cents'];
                        $prorationCreditAmount = round($prorationCreditCents / 100, 2);
                        $netCents = max(0, ($basePriceCents - $discountCents) - $prorationCreditCents);
                        $finalPrice = round($netCents / 100, 2);
                        $prorationNotes = sprintf(
                            'prorated_upgrade:credit_cents=%d;from_sub_id=%d',
                            $prorationCreditCents,
                            (int) $existingFamilySub->id
                        );
                    } elseif ($changeType === 'downgrade') {
                        $scheduledDowngradeStart = Carbon::parse($existingFamilySub->expires_at)->utc();
                        $prorationNotes = sprintf(
                            'scheduled_downgrade:from_sub_id=%d;starts_at=%s',
                            (int) $existingFamilySub->id,
                            $scheduledDowngradeStart->toIso8601String()
                        );
                    }
                }
            }

            if ($subId === null) {
                $scheduledStart = $scheduledDowngradeStart;
                if ($scheduledStart === null && $planType === 'family' && $scheduleAfterExisting) {
                    $latestPaidThrough = DB::table('tenant_subscriptions')
                        ->where('tenant_id', $tenant->id)
                        ->where('plan_type', 'module')
                        ->where('status', 'active')
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '>', $now)
                        ->max('expires_at');

                    if ($latestPaidThrough) {
                        $scheduledStart = Carbon::parse($latestPaidThrough)->utc();
                    }
                }

                $subPayload = [
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenant->id,
                    'plan_id' => $plan->id,
                    'promo_code_id' => $promo?->id,
                    'plan_name' => $plan->slug ?? $plan->name,
                    'status' => 'pending',
                    'billing_cycle' => $resolvedCycle,
                    'agreed_price' => $finalPrice,
                    'discount_amount' => round($discountAmount + $prorationCreditAmount, 2),
                    'price' => $finalPrice,
                    'currency' => $planCurrency,
                    'entitlements_json' => json_encode($planType === 'module' ? [$selectedModule] : ($planType === 'family' ? [] : $planModules)),
                    'max_outlets' => (int) ($plan->max_outlets ?? $tenant->max_outlets ?? 5),
                    'max_registers' => (int) ($plan->max_registers ?? $tenant->max_registers ?? 10),
                    'max_users' => (int) ($plan->max_users ?? $tenant->max_users ?? 25),
                    'starts_at' => $scheduledStart,
                    'expires_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if ($prorationNotes !== null && Schema::hasColumn('tenant_subscriptions', 'notes')) {
                    $subPayload['notes'] = $prorationNotes;
                }

                if (Schema::hasColumn('tenant_subscriptions', 'plan_type')) {
                    $subPayload['plan_type'] = $planType;
                }

                $subId = DB::table('tenant_subscriptions')->insertGetId($subPayload);

                if ($planType === 'module' && $selectedModule !== null && Schema::hasTable('subscription_entitlements')) {
                    DB::table('subscription_entitlements')->insert([
                        'tenant_subscription_id' => $subId,
                        'module_id' => $selectedModule,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            $payment = SubscriptionPayment::create([
                'uuid' => (string) Str::uuid(),
                'tenant_subscription_id' => $subId,
                'provider_account_id' => $providerAccount->id,
                'merchant_reference' => 'CB-SUB-'.$tenant->id.'-'.Str::upper(Str::random(10)),
                'expected_amount' => $finalPrice,
                'expected_currency' => $planCurrency,
                'status' => 'pending',
                'expires_at' => $now->copy()->addMinutes(30),
            ]);

            if ($promo) {
                $promo->increment('times_used');
                PlatformPromoRedemption::create([
                    'promo_code_id' => $promo->id,
                    'tenant_id' => $tenant->id,
                    'tenant_subscription_id' => $subId,
                    'subscription_payment_id' => $payment->id,
                    'discount_amount' => $discountAmount,
                    'currency' => $planCurrency,
                    'status' => 'reserved',
                ]);
            }

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $subId,
                'subscription_payment_id' => $payment->id,
                'event_type' => 'checkout_initiated',
                'amount' => $payment->expected_amount,
                'currency' => $payment->expected_currency,
                'old_values' => null,
                'new_values' => array_filter([
                    'status' => 'pending',
                    'plan' => $plan->slug ?? $plan->name,
                    'change_type' => $changeType,
                    'promo_code' => $promo?->code,
                    'discount_amount' => $promo ? $discountAmount : null,
                    'proration_credit' => $prorationCreditAmount > 0 ? $prorationCreditAmount : null,
                    'scheduled_starts_at' => $scheduledDowngradeStart?->toIso8601String(),
                ], fn ($v) => $v !== null),
                'triggered_by' => $actorId,
                'created_at' => $now,
            ]);

            return [
                'tenant_subscription_id' => $subId,
                'payment' => $payment,
                'change_type' => $changeType,
                'proration_credit' => $prorationCreditAmount,
                'scheduled_starts_at' => $scheduledDowngradeStart?->toIso8601String(),
            ];
        });
    }

    /**
     * Idempotently verify and apply a provider webhook event inside a row-locked transaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: string, applied: bool, payment_status?: string, reason?: string}
     */
    public function processWebhookEvent(
        PaymentProviderAccount $providerAccount,
        string $eventId,
        string $eventType,
        array $payload,
        ?string $signature = null
    ): array {
        if (! $this->allowsProvider($providerAccount)) {
            return ['status' => 'rejected', 'applied' => false, 'reason' => 'Payment provider is unavailable.'];
        }

        $payload = $this->paymentEventFields($payload);
        $result = DB::transaction(function () use ($providerAccount, $eventId, $eventType, $payload, $signature) {
            $receipt = SubscriptionPaymentWebhookEvent::query()->createOrFirst([
                'provider_account_id' => $providerAccount->id,
                'event_id' => $eventId,
            ], [
                'event_type' => $eventType,
                'payload' => $payload,
                'signature' => $signature ? hash('sha256', $signature) : null,
                'status' => 'pending',
                'attempts' => 0,
            ]);
            $webhookEvent = SubscriptionPaymentWebhookEvent::query()->lockForUpdate()->findOrFail($receipt->id);

            if (in_array($webhookEvent->status, ['processed', 'ignored_duplicate'], true)) {
                return [
                    'status' => 'duplicate',
                    'applied' => false,
                    'reason' => 'Webhook event already processed.',
                ];
            }

            $webhookEvent->update([
                'attempts' => $webhookEvent->attempts + 1,
                'event_type' => $eventType,
                'payload' => $payload,
                'signature' => $signature ? hash('sha256', $signature) : null,
                'error_message' => null,
            ]);

            if (empty($payload['merchant_id']) || (string) $payload['merchant_id'] !== (string) $providerAccount->merchant_id) {
                $webhookEvent->update([
                    'status' => 'rejected',
                    'error_message' => 'Merchant ID missing or mismatch.',
                    'processed_at' => now(),
                ]);

                return ['status' => 'rejected', 'applied' => false, 'reason' => 'Merchant ID missing or mismatch.'];
            }

            $merchantRef = (string) ($payload['merchant_reference'] ?? '');
            $tranId = (string) ($payload['tran_id'] ?? '');

            if ($merchantRef === '') {
                $webhookEvent->update([
                    'status' => 'rejected',
                    'error_message' => 'merchant_reference is required.',
                    'processed_at' => now(),
                ]);

                return ['status' => 'rejected', 'applied' => false, 'reason' => 'merchant_reference is required.'];
            }

            $payment = SubscriptionPayment::where('provider_account_id', $providerAccount->id)
                ->where('merchant_reference', $merchantRef)
                ->lockForUpdate()
                ->first();

            if (! $payment || ($tranId !== '' && ! empty($payment->tran_id) && (string) $payment->tran_id !== $tranId)) {
                $webhookEvent->update([
                    'status' => 'rejected',
                    'error_message' => 'Matching subscription payment not found or transaction mismatch.',
                    'processed_at' => now(),
                ]);

                return ['status' => 'rejected', 'applied' => false, 'reason' => 'Payment not found or transaction mismatch.'];
            }

            $providerStatus = strtolower((string) ($payload['status'] ?? ''));

            if (in_array($providerStatus, ['reversed', 'refunded'], true)) {
                $now = now();
                $oldPayStatus = (string) $payment->status;
                $wasApplied = $payment->applied_at !== null;
                $payment->update([
                    'status' => $providerStatus,
                    'tran_id' => $tranId !== '' ? $tranId : $payment->tran_id,
                ]);

                $tenantIdForRevoke = null;
                if (! $wasApplied) {
                    $this->releasePromo($payment);
                }
                if ($wasApplied) {
                    $sub = DB::table('tenant_subscriptions')->where('id', $payment->tenant_subscription_id)->first();
                    if ($sub) {
                        $tenantIdForRevoke = (int) $sub->tenant_id;
                        $this->cancelPaidSubscription($sub, $now);
                    }
                }

                SubscriptionBillingEvent::create([
                    'tenant_subscription_id' => $payment->tenant_subscription_id,
                    'subscription_payment_id' => $payment->id,
                    'event_type' => 'payment_'.$providerStatus,
                    'amount' => $payment->expected_amount,
                    'currency' => $payment->expected_currency,
                    'old_values' => ['status' => $oldPayStatus],
                    'new_values' => ['status' => $providerStatus, 'entitlements_revoked' => $wasApplied],
                    'created_at' => $now,
                ]);
                $webhookEvent->update([
                    'subscription_payment_id' => $payment->id,
                    'status' => 'processed',
                    'processed_at' => $now,
                ]);

                return [
                    'status' => 'processed',
                    'applied' => false,
                    'revoked' => $wasApplied,
                    'tenant_id' => $tenantIdForRevoke,
                    'payment_status' => $providerStatus,
                ];
            }

            if ($payment->applied_at !== null) {
                $webhookEvent->update([
                    'subscription_payment_id' => $payment->id,
                    'status' => 'ignored_duplicate',
                    'processed_at' => now(),
                ]);

                return [
                    'status' => 'already_applied',
                    'applied' => false,
                    'payment_status' => $payment->status,
                ];
            }

            if (in_array($providerStatus, ['expired', 'failed', 'cancelled'], true)) {
                $this->releasePromo($payment);
                $payment->update([
                    'status' => $providerStatus,
                    'tran_id' => $tranId !== '' ? $tranId : $payment->tran_id,
                ]);
                SubscriptionBillingEvent::create([
                    'tenant_subscription_id' => $payment->tenant_subscription_id,
                    'subscription_payment_id' => $payment->id,
                    'event_type' => 'payment_'.$providerStatus,
                    'amount' => $payment->expected_amount,
                    'currency' => $payment->expected_currency,
                    'old_values' => ['status' => 'pending'],
                    'new_values' => ['status' => $providerStatus],
                    'created_at' => now(),
                ]);
                $webhookEvent->update([
                    'subscription_payment_id' => $payment->id,
                    'status' => 'processed',
                    'processed_at' => now(),
                ]);

                return ['status' => 'processed', 'applied' => false, 'payment_status' => $providerStatus];
            }

            if (! in_array($providerStatus, ['paid', 'completed', 'succeeded'], true)) {
                $webhookEvent->update([
                    'subscription_payment_id' => $payment->id,
                    'status' => 'ignored',
                    'processed_at' => now(),
                ]);

                return ['status' => 'ignored', 'applied' => false, 'payment_status' => $payment->status];
            }

            $amount = (string) ($payload['paid_amount'] ?? '');
            $paidAmount = preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $amount) ? (float) $amount : null;
            $paidCurrency = strtoupper((string) ($payload['paid_currency'] ?? ''));
            $paidCurrency = preg_match('/^[A-Z]{3}$/D', $paidCurrency) ? $paidCurrency : null;
            $expectedCents = (int) round(((float) $payment->expected_amount) * 100);
            $paidCents = $paidAmount !== null ? (int) round($paidAmount * 100) : -1;

            if ($paidCents !== $expectedCents || $paidCurrency !== strtoupper((string) $payment->expected_currency)) {
                $payment->update([
                    'status' => 'mismatch',
                    'paid_amount' => $paidAmount,
                    'paid_currency' => $paidCurrency,
                ]);
                SubscriptionBillingEvent::create([
                    'tenant_subscription_id' => $payment->tenant_subscription_id,
                    'subscription_payment_id' => $payment->id,
                    'event_type' => 'payment_mismatch',
                    'amount' => $paidAmount,
                    'currency' => $paidCurrency ?: $payment->expected_currency,
                    'old_values' => ['expected_amount' => $payment->expected_amount, 'expected_currency' => $payment->expected_currency],
                    'new_values' => ['paid_amount' => $paidAmount, 'paid_currency' => $paidCurrency],
                    'created_at' => now(),
                ]);
                $webhookEvent->update([
                    'subscription_payment_id' => $payment->id,
                    'status' => 'rejected',
                    'error_message' => 'Amount or currency mismatch.',
                    'processed_at' => now(),
                ]);

                return [
                    'status' => 'rejected',
                    'applied' => false,
                    'payment_status' => 'mismatch',
                    'reason' => 'Amount or currency mismatch.',
                ];
            }

            $now = now();
            if (! $this->redeemPromo($payment, $now)) {
                $webhookEvent->update([
                    'subscription_payment_id' => $payment->id,
                    'status' => 'rejected',
                    'error_message' => 'The promo reservation expired and requires manual reconciliation.',
                    'processed_at' => $now,
                ]);

                return ['status' => 'rejected', 'applied' => false, 'reason' => $webhookEvent->error_message];
            }
            $payment->update([
                'status' => 'paid',
                'paid_amount' => $paidAmount,
                'paid_currency' => $paidCurrency,
                'tran_id' => $tranId !== '' ? $tranId : $payment->tran_id,
                'bank_ref' => $payload['bank_ref'] ?? $payment->bank_ref,
                'paid_at' => $now,
                'verified_at' => $now,
                'applied_at' => $now,
            ]);

            $sub = DB::table('tenant_subscriptions')->where('id', $payment->tenant_subscription_id)->first();
            $tenantIdForCache = null;
            if ($sub) {
                $tenantIdForCache = (int) $sub->tenant_id;
                $activatedAddons = app(SubscriptionAddonService::class)->activateAddonsForPayment($payment, $now);
                if ($activatedAddons > 0) {
                    $this->recalculateTenantQuotasFromActiveSubscriptions($tenantIdForCache, $now);
                } else {
                    $this->activateSubscriptionAndEntitlements($sub, $now);
                }
            }

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $payment->tenant_subscription_id,
                'subscription_payment_id' => $payment->id,
                'event_type' => 'payment_applied',
                'amount' => $paidAmount,
                'currency' => $paidCurrency,
                'old_values' => ['status' => 'pending'],
                'new_values' => ['status' => 'paid', 'subscription_status' => 'active'],
                'created_at' => $now,
            ]);

            $webhookEvent->update([
                'subscription_payment_id' => $payment->id,
                'status' => 'processed',
                'processed_at' => $now,
            ]);

            return [
                'status' => 'processed',
                'applied' => true,
                'payment_status' => 'paid',
                'tenant_id' => $tenantIdForCache,
                'amount' => $paidAmount,
                'currency' => $paidCurrency,
            ];
        }, 3);

        if (! empty($result['revoked']) && ! empty($result['tenant_id'])) {
            app(ModuleEntitlementService::class)->invalidateTenantCache((int) $result['tenant_id']);
        }

        if (! empty($result['applied']) && ! empty($result['tenant_id'])) {
            app(ModuleEntitlementService::class)->invalidateTenantCache((int) $result['tenant_id']);
            if (class_exists(NotificationInboxService::class)) {
                NotificationInboxService::dispatch(
                    title: 'Subscription Payment Verified',
                    message: "Payment of {$result['amount']} {$result['currency']} verified and subscription activated.",
                    category: 'billing',
                    severity: 'info',
                    tenantId: (int) $result['tenant_id'],
                    targetRole: 'organization'
                );
            }
        }

        return $result;
    }

    /**
     * Manual platform super-admin payment override with mandatory audit reason.
     *
     * @return array{status: string, payment_status: string}
     */
    public function manualOverridePayment(
        SubscriptionPayment $payment,
        string $targetStatus,
        string $reason,
        User $actor,
        ?string $ip = null
    ): array {
        $now = now();

        [$tenantId, $oldStatus] = DB::transaction(function () use ($payment, $targetStatus, $reason, $actor, $now) {
            $locked = SubscriptionPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();
            $oldStatus = (string) $locked->status;

            $updates = ['status' => $targetStatus];
            $firstApplication = $targetStatus === 'paid' && $locked->applied_at === null;
            if ($firstApplication && ! $this->redeemPromo($locked, $now)) {
                throw ValidationException::withMessages(['status' => 'The promo reservation is no longer available.']);
            }
            if ($locked->applied_at === null && in_array($targetStatus, ['failed', 'expired', 'cancelled', 'refunded', 'reversed'], true)) {
                $this->releasePromo($locked);
            }
            if ($firstApplication) {
                $updates['paid_amount'] = $locked->expected_amount;
                $updates['paid_currency'] = $locked->expected_currency;
                $updates['paid_at'] = $now;
                $updates['verified_at'] = $now;
                $updates['applied_at'] = $now;
            }
            $locked->update($updates);

            $sub = DB::table('tenant_subscriptions')->where('id', $locked->tenant_subscription_id)->first();
            if ($sub && $firstApplication) {
                $activatedAddons = app(SubscriptionAddonService::class)->activateAddonsForPayment($locked, $now);
                if ($activatedAddons > 0) {
                    $this->recalculateTenantQuotasFromActiveSubscriptions((int) $sub->tenant_id, $now);
                } else {
                    $this->activateSubscriptionAndEntitlements($sub, $now);
                }
            }
            if ($sub && $locked->applied_at !== null && in_array($targetStatus, ['refunded', 'reversed'], true)) {
                $this->cancelPaidSubscription($sub, $now);
            }

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $locked->tenant_subscription_id,
                'subscription_payment_id' => $locked->id,
                'event_type' => 'manual_override',
                'amount' => $locked->expected_amount,
                'currency' => $locked->expected_currency,
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => $targetStatus, 'reason' => $reason],
                'triggered_by' => $actor->id,
                'created_at' => $now,
            ]);

            return [$sub ? (int) $sub->tenant_id : null, $oldStatus];
        }, 3);

        if ($tenantId) {
            app(ModuleEntitlementService::class)->invalidateTenantCache($tenantId);
        }

        if (class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $actor->id,
                $actor->name ?? $actor->email ?? 'super_admin',
                'billing.payment_manual_override',
                'billing',
                $ip,
                [
                    'payment_uuid' => $payment->uuid,
                    'old_status' => $oldStatus,
                    'new_status' => $targetStatus,
                    'reason' => $reason,
                ]
            );
        }

        return ['status' => 'overridden', 'payment_status' => $targetStatus];
    }

    /**
     * Expire stale pending payments and apply grace-period / suspension lifecycle rules.
     * Never deletes customer data.
     *
     * @return array{expired_payments: int, past_due: int, suspended: int}
     */
    public function reconcilePendingAndExpired(int $graceDays = 14): array
    {
        $now = now()->utc();
        $expiredPayments = 0;
        $cancelled = 0;
        $pastDue = 0;
        $suspended = 0;

        // Release reservations on terminal payments written by older versions.
        PlatformPromoRedemption::query()->where('status', 'reserved')
            ->whereIn('subscription_payment_id', SubscriptionPayment::query()->whereNull('applied_at')
                ->whereIn('status', ['expired', 'failed', 'cancelled', 'refunded', 'reversed'])->select('id'))
            ->chunkById(100, function ($redemptions) {
                foreach ($redemptions as $redemption) {
                    DB::transaction(function () use ($redemption) {
                        $payment = SubscriptionPayment::query()->lockForUpdate()->find($redemption->subscription_payment_id);
                        if ($payment && $payment->applied_at === null && in_array($payment->status, ['expired', 'failed', 'cancelled', 'refunded', 'reversed'], true)) {
                            $this->releasePromo($payment);
                        }
                    }, 3);
                }
            });

        // 1. Expire stale pending payments past expires_at
        $stalePayments = SubscriptionPayment::whereIn('status', ['pending', 'mismatch'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->get();

        foreach ($stalePayments as $payment) {
            DB::transaction(function () use ($payment, $now, &$expiredPayments) {
                $locked = SubscriptionPayment::where('id', $payment->id)->lockForUpdate()->first();
                if (! $locked || ! in_array($locked->status, ['pending', 'mismatch'], true)) {
                    return;
                }
                $this->releasePromo($locked);
                $locked->update(['status' => 'expired']);
                DB::table('tenant_subscriptions')
                    ->where('id', $locked->tenant_subscription_id)
                    ->where('status', 'pending')
                    ->update(['status' => 'expired', 'updated_at' => $now]);

                SubscriptionBillingEvent::create([
                    'tenant_subscription_id' => $locked->tenant_subscription_id,
                    'subscription_payment_id' => $locked->id,
                    'event_type' => 'payment_expired',
                    'amount' => $locked->expected_amount,
                    'currency' => $locked->expected_currency,
                    'old_values' => ['status' => 'pending'],
                    'new_values' => ['status' => 'expired'],
                    'created_at' => $now,
                ]);
                $expiredPayments++;
            });
        }

        // 1.5 Finalize voluntary end-of-period cancellations whose paid period has ended (skip 14-day grace period).
        $hasCancelAtEnd = Schema::hasColumn('tenant_subscriptions', 'cancel_at_period_end');
        if ($hasCancelAtEnd) {
            $scheduledCancellations = DB::table('tenant_subscriptions')
                ->where('status', 'active')
                ->where('cancel_at_period_end', true)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->get(['id', 'tenant_id']);

            foreach ($scheduledCancellations as $candidate) {
                $didCancel = DB::transaction(function () use ($candidate, $now) {
                    DB::table('tenants')->where('id', $candidate->tenant_id)->lockForUpdate()->first();
                    $lockedSub = DB::table('tenant_subscriptions')
                        ->where('id', $candidate->id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        ! $lockedSub
                        || $lockedSub->status !== 'active'
                        || ! (bool) ($lockedSub->cancel_at_period_end ?? false)
                        || empty($lockedSub->expires_at)
                        || Carbon::parse($lockedSub->expires_at)->utc()->gt($now)
                    ) {
                        return 0;
                    }

                    DB::table('tenant_subscriptions')
                        ->where('id', $lockedSub->id)
                        ->update([
                            'status' => 'cancelled',
                            'cancel_at_period_end' => false,
                            'cancelled_at' => $now,
                            'grace_period_ends_at' => null,
                            'updated_at' => $now,
                        ]);

                    $this->rebuildDerivedEntitlementsForTenant((int) $lockedSub->tenant_id, $now);
                    $this->recalculateTenantQuotasFromActiveSubscriptions((int) $lockedSub->tenant_id, $now);

                    SubscriptionBillingEvent::create([
                        'tenant_subscription_id' => $lockedSub->id,
                        'event_type' => 'subscription_cancelled',
                        'old_values' => ['status' => 'active', 'cancel_at_period_end' => true],
                        'new_values' => [
                            'status' => 'cancelled',
                            'cancelled_at' => $now->toIso8601String(),
                            'grace_period_skipped' => true,
                        ],
                        'created_at' => $now,
                    ]);

                    return 1;
                }, 3);

                if ($didCancel) {
                    app(ModuleEntitlementService::class)->invalidateTenantCache((int) $candidate->tenant_id);
                    $this->recordBillingAudit(
                        'subscription_cancelled',
                        (int) $candidate->tenant_id,
                        (int) $candidate->id,
                        null,
                        ['reason' => 'scheduled_end_of_period']
                    );
                    $cancelled += $didCancel;
                }
            }
        }

        // 2. Move expired active subscriptions into past_due (grace window) using inclusive <= cutoff.
        $newlyPastDueQuery = DB::table('tenant_subscriptions')
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now);
        if ($hasCancelAtEnd) {
            $newlyPastDueQuery->where('cancel_at_period_end', false);
        }
        $newlyPastDue = $newlyPastDueQuery->get();

        foreach ($newlyPastDue as $sub) {
            $pastDue += DB::transaction(function () use ($sub, $now, $graceDays) {
                $lockedSub = DB::table('tenant_subscriptions')
                    ->where('id', $sub->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedSub || $lockedSub->status !== 'active' || empty($lockedSub->expires_at) || Carbon::parse($lockedSub->expires_at)->utc()->gt($now)) {
                    return 0;
                }

                $graceEndsAt = $lockedSub->grace_period_ends_at
                    ? Carbon::parse($lockedSub->grace_period_ends_at)->utc()
                    : Carbon::parse($lockedSub->expires_at)->utc()->addDays($graceDays);

                $updates = [
                    'status' => 'past_due',
                    'grace_period_ends_at' => $graceEndsAt,
                    'updated_at' => $now,
                ];

                $updated = DB::table('tenant_subscriptions')
                    ->where('id', $lockedSub->id)
                    ->where('status', 'active')
                    ->update($updates);

                if ($updated) {
                    SubscriptionBillingEvent::create([
                        'tenant_subscription_id' => $lockedSub->id,
                        'event_type' => 'subscription_past_due',
                        'old_values' => ['status' => 'active'],
                        'new_values' => ['status' => 'past_due', 'grace_period_ends_at' => $graceEndsAt->toIso8601String()],
                        'created_at' => $now,
                    ]);
                }

                return $updated;
            }, 3);
        }

        // 3. Suspend active or past_due subscriptions whose grace deadline has arrived (inclusive <=),
        // even if the hourly worker missed the entire grace window.
        $graceCutoff = $now->copy()->subDays($graceDays);
        $hasSuspendedAt = Schema::hasColumn('tenant_subscriptions', 'suspended_at');

        $candidates = DB::table('tenant_subscriptions')
            ->whereIn('status', ['active', 'past_due'])
            ->whereNotNull('expires_at')
            ->where(function ($query) use ($now, $graceCutoff) {
                $query->where(function ($withDeadline) use ($now) {
                    $withDeadline->whereNotNull('grace_period_ends_at')
                        ->where('grace_period_ends_at', '<=', $now);
                })->orWhere(function ($fallback) use ($graceCutoff) {
                    $fallback->whereNull('grace_period_ends_at')
                        ->where('expires_at', '<=', $graceCutoff);
                });
            })
            ->get(['id', 'tenant_id']);

        foreach ($candidates as $candidate) {
            $updated = DB::transaction(function () use ($candidate, $now, $graceCutoff, $hasSuspendedAt) {
                DB::table('tenants')->where('id', $candidate->tenant_id)->lockForUpdate()->first();
                $lockedSub = DB::table('tenant_subscriptions')
                    ->where('id', $candidate->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedSub || ! in_array($lockedSub->status, ['active', 'past_due'], true) || empty($lockedSub->expires_at)) {
                    return 0;
                }

                // Recheck deadline under lock so a simultaneous renewal always wins
                $deadlineReached = $lockedSub->grace_period_ends_at !== null
                    ? Carbon::parse($lockedSub->grace_period_ends_at)->utc()->lte($now)
                    : Carbon::parse($lockedSub->expires_at)->utc()->lte($graceCutoff);

                if (! $deadlineReached) {
                    return 0;
                }

                $oldStatus = (string) $lockedSub->status;
                $updates = [
                    'status' => 'suspended',
                    'updated_at' => $now,
                ];
                if ($hasSuspendedAt) {
                    $updates['suspended_at'] = $now;
                }

                DB::table('tenant_subscriptions')->where('id', $lockedSub->id)->update($updates);
                $this->rebuildDerivedEntitlementsForTenant((int) $lockedSub->tenant_id, $now);

                SubscriptionBillingEvent::create([
                    'tenant_subscription_id' => $lockedSub->id,
                    'event_type' => 'subscription_suspended',
                    'old_values' => ['status' => $oldStatus],
                    'new_values' => ['status' => 'suspended', 'entitlements_revoked' => true],
                    'created_at' => $now,
                ]);

                return 1;
            }, 3);

            if ($updated) {
                app(ModuleEntitlementService::class)->invalidateTenantCache((int) $candidate->tenant_id);
                $suspended += $updated;
            }
        }

        return [
            'expired_payments' => $expiredPayments,
            'cancelled' => $cancelled,
            'past_due' => $pastDue,
            'suspended' => $suspended,
        ];
    }

    /**
     * Schedule an active subscription for cancellation at the end of its paid billing period.
     *
     * @return array{subscription: object, already_scheduled: bool}
     */
    public function scheduleCancellation(
        Tenant $tenant,
        string $subscriptionUuid,
        string $reason,
        ?string $feedback,
        ?int $actorId = null,
        ?string $ip = null,
        bool $requestRefund = false
    ): array {
        $now = now()->utc();

        $result = DB::transaction(function () use ($tenant, $subscriptionUuid, $reason, $feedback, $actorId, $now, $requestRefund) {
            DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->firstOrFail();

            $sub = DB::table('tenant_subscriptions')
                ->where('tenant_id', $tenant->id)
                ->where('uuid', $subscriptionUuid)
                ->lockForUpdate()
                ->first();

            if (! $sub) {
                throw new ModelNotFoundException('Subscription not found for this organization.');
            }

            if (strtolower((string) $sub->status) !== 'active') {
                throw new \InvalidArgumentException('Only active subscriptions can be scheduled for cancellation.');
            }

            if (empty($sub->expires_at) || Carbon::parse($sub->expires_at)->utc()->lte($now)) {
                throw new \InvalidArgumentException('This subscription has already expired and cannot be scheduled for cancellation.');
            }

            // Idempotent duplicate cancellation protection: do not emit duplicate events
            if ((bool) ($sub->cancel_at_period_end ?? false)) {
                $existingRefund = Schema::hasTable('subscription_refund_requests')
                    ? SubscriptionRefundRequest::where('tenant_subscription_id', $sub->id)
                        ->whereIn('status', ['pending', 'approved', 'processing', 'reconciling'])
                        ->orderByDesc('id')
                        ->first()
                    : null;

                return [
                    'subscription' => $sub,
                    'already_scheduled' => true,
                    'refund_request' => $existingRefund,
                ];
            }

            // Prevent conflicting cancellation while a pending renewal/checkout payment exists
            $hasPendingPayment = SubscriptionPayment::query()
                ->where('tenant_subscription_id', $sub->id)
                ->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->exists();

            if ($hasPendingPayment) {
                throw new \InvalidArgumentException('Cannot cancel while a pending payment is awaiting confirmation.');
            }

            $cleanFeedback = $feedback !== null && trim($feedback) !== '' ? trim($feedback) : null;

            DB::table('tenant_subscriptions')
                ->where('id', $sub->id)
                ->update([
                    'cancel_at_period_end' => true,
                    'cancel_requested_at' => $now,
                    'cancel_requested_by' => $actorId,
                    'cancellation_reason' => $reason,
                    'cancellation_feedback' => $cleanFeedback,
                    'updated_at' => $now,
                ]);

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $sub->id,
                'event_type' => 'subscription_cancel_requested',
                'old_values' => ['cancel_at_period_end' => false],
                'new_values' => array_filter([
                    'cancel_at_period_end' => true,
                    'reason' => $reason,
                    'request_refund' => $requestRefund,
                    'expires_at' => Carbon::parse($sub->expires_at)->utc()->toIso8601String(),
                ], fn ($v) => $v !== null),
                'triggered_by' => $actorId,
                'created_at' => $now,
            ]);

            $refundRequest = null;
            if ($requestRefund && Schema::hasTable('subscription_refund_requests')) {
                $preview = $this->computeRefundPreviewForSub($sub, $now);
                if ($preview['eligible'] && $preview['payment_id'] !== null && $preview['estimated_refund_amount'] > 0) {
                    $idempotencyKey = 'cancel:'.$sub->uuid.':'.$preview['payment_uuid'];
                    $existing = SubscriptionRefundRequest::where('idempotency_key', $idempotencyKey)->first();
                    if ($existing) {
                        $refundRequest = $existing;
                    } else {
                        $refundRequest = SubscriptionRefundRequest::create([
                            'uuid' => (string) Str::uuid(),
                            'refund_reference' => 'REF-'.Str::upper(Str::random(8)),
                            'tenant_id' => $tenant->id,
                            'tenant_subscription_id' => $sub->id,
                            'subscription_payment_id' => $preview['payment_id'],
                            'requested_by' => $actorId,
                            'refund_type' => $preview['policy'] === 'full' ? 'full' : 'prorated',
                            'original_amount' => $preview['original_amount'],
                            'requested_amount' => $preview['estimated_refund_amount'],
                            'refunded_amount' => 0.00,
                            'currency' => $preview['currency'],
                            'reason' => $reason,
                            'details' => $cleanFeedback,
                            'status' => 'pending',
                            'idempotency_key' => $idempotencyKey,
                        ]);

                        SubscriptionBillingEvent::create([
                            'tenant_subscription_id' => $sub->id,
                            'subscription_payment_id' => $preview['payment_id'],
                            'event_type' => 'refund_requested',
                            'amount' => $preview['estimated_refund_amount'],
                            'currency' => $preview['currency'],
                            'old_values' => ['payment_status' => 'paid'],
                            'new_values' => [
                                'refund_request_uuid' => $refundRequest->uuid,
                                'refund_reference' => $refundRequest->refund_reference,
                                'refund_type' => $refundRequest->refund_type,
                                'reason' => $reason,
                                'source' => 'auto_on_cancel',
                            ],
                            'triggered_by' => $actorId,
                            'created_at' => $now,
                        ]);
                    }
                }
            }

            $updated = DB::table('tenant_subscriptions')->where('id', $sub->id)->first();

            return [
                'subscription' => $updated,
                'already_scheduled' => false,
                'refund_request' => $refundRequest,
            ];
        }, 3);

        if (! $result['already_scheduled']) {
            app(ModuleEntitlementService::class)->invalidateTenantCache((int) $tenant->id);
            $this->recordBillingAudit(
                'subscription_cancel_requested',
                (int) $tenant->id,
                (int) $result['subscription']->id,
                $actorId,
                [
                    'reason' => $reason,
                    'expires_at' => $result['subscription']->expires_at,
                    'refund_request_uuid' => $result['refund_request']?->uuid,
                ],
                $ip
            );
        }

        return $result;
    }

    /**
     * Server-side refund preview calculation for a tenant subscription (never trusts client amounts).
     *
     * @return array<string, mixed>
     */
    public function previewRefundForSubscription(Tenant $tenant, string $subscriptionUuid): array
    {
        $sub = DB::table('tenant_subscriptions')
            ->where('tenant_id', $tenant->id)
            ->where('uuid', $subscriptionUuid)
            ->first();

        if (! $sub) {
            throw new ModelNotFoundException('Subscription not found for this organization.');
        }

        return $this->computeRefundPreviewForSub($sub, now()->utc());
    }

    /**
     * @return array<string, mixed>
     */
    private function computeRefundPreviewForSub(object $sub, Carbon $now): array
    {
        $payment = SubscriptionPayment::query()
            ->where('tenant_subscription_id', $sub->id)
            ->where('status', 'paid')
            ->whereNotNull('paid_at')
            ->whereNotNull('verified_at')
            ->whereNotNull('applied_at')
            ->orderByDesc('id')
            ->first();

        if (! $payment) {
            return [
                'eligible' => false,
                'policy' => 'none',
                'payment_id' => null,
                'payment_uuid' => null,
                'merchant_reference' => null,
                'original_amount' => 0.0,
                'remaining_refundable_amount' => 0.0,
                'estimated_refund_amount' => 0.0,
                'currency' => strtoupper((string) ($sub->currency ?? 'USD')),
                'reason_if_ineligible' => 'No verified paid payment found for this subscription.',
            ];
        }

        $paidCents = (int) round(((float) ($payment->paid_amount ?? $payment->expected_amount)) * 100);
        $currency = strtoupper((string) ($payment->paid_currency ?? $payment->expected_currency ?? 'USD'));

        $reservedCents = 0;
        if (Schema::hasTable('subscription_refund_requests')) {
            $reservedSum = (float) SubscriptionRefundRequest::query()
                ->where('subscription_payment_id', $payment->id)
                ->whereIn('status', ['pending', 'approved', 'processing', 'reconciling', 'completed'])
                ->selectRaw('COALESCE(SUM(CASE WHEN status IN ("approved", "completed") THEN COALESCE(refunded_amount, approved_amount, requested_amount) ELSE requested_amount END), 0) as total')
                ->value('total');
            $reservedCents = (int) round($reservedSum * 100);
        }

        $remainingRefundableCents = max(0, $paidCents - $reservedCents);
        if ($remainingRefundableCents <= 0) {
            return [
                'eligible' => false,
                'policy' => 'none',
                'payment_id' => $payment->id,
                'payment_uuid' => $payment->uuid,
                'merchant_reference' => $payment->merchant_reference,
                'original_amount' => round($paidCents / 100, 2),
                'remaining_refundable_amount' => 0.0,
                'estimated_refund_amount' => 0.0,
                'currency' => $currency,
                'reason_if_ineligible' => 'This payment already has a pending or completed refund covering the full amount.',
            ];
        }

        $startsAt = ! empty($sub->starts_at)
            ? Carbon::parse($sub->starts_at)->utc()
            : Carbon::parse($payment->paid_at)->utc();
        $expiresAt = ! empty($sub->expires_at) ? Carbon::parse($sub->expires_at)->utc() : null;

        if (! $expiresAt || $expiresAt->lte($now)) {
            return [
                'eligible' => false,
                'policy' => 'none',
                'payment_id' => $payment->id,
                'payment_uuid' => $payment->uuid,
                'merchant_reference' => $payment->merchant_reference,
                'original_amount' => round($paidCents / 100, 2),
                'remaining_refundable_amount' => round($remainingRefundableCents / 100, 2),
                'estimated_refund_amount' => 0.0,
                'currency' => $currency,
                'reason_if_ineligible' => 'The paid service period has already ended.',
            ];
        }

        $totalSeconds = max(1, $startsAt->diffInSeconds($expiresAt, false));
        $remainingSeconds = max(0, $now->diffInSeconds($expiresAt, false));
        $ratio = min(1.0, $remainingSeconds / $totalSeconds);

        $paidAt = Carbon::parse($payment->paid_at)->utc();
        $isWithinFullWindow = $paidAt->diffInHours($now) <= 24;
        $estimatedCents = $isWithinFullWindow
            ? $remainingRefundableCents
            : min($remainingRefundableCents, (int) round($paidCents * $ratio));

        $policy = $estimatedCents >= $paidCents ? 'full' : 'prorated';

        return [
            'eligible' => $estimatedCents > 0,
            'policy' => $estimatedCents > 0 ? $policy : 'none',
            'payment_id' => $payment->id,
            'payment_uuid' => $payment->uuid,
            'merchant_reference' => $payment->merchant_reference,
            'original_amount' => round($paidCents / 100, 2),
            'remaining_refundable_amount' => round($remainingRefundableCents / 100, 2),
            'estimated_refund_amount' => round($estimatedCents / 100, 2),
            'currency' => $currency,
            'service_starts_at' => $startsAt->toIso8601String(),
            'service_ends_at' => $expiresAt->toIso8601String(),
            'reason_if_ineligible' => null,
        ];
    }

    /**
     * Allow an organization to withdraw a pending refund request before admin review.
     */
    public function withdrawRefundRequest(
        Tenant $tenant,
        string $refundUuid,
        ?int $actorId = null,
        ?string $ip = null
    ): SubscriptionRefundRequest {
        $now = now()->utc();

        $withdrawn = DB::transaction(function () use ($tenant, $refundUuid, $actorId, $now) {
            $req = SubscriptionRefundRequest::query()
                ->where('uuid', $refundUuid)
                ->where('tenant_id', $tenant->id)
                ->lockForUpdate()
                ->first();

            if (! $req) {
                throw new ModelNotFoundException('Refund request not found.');
            }

            if ($req->status !== 'pending') {
                throw new \InvalidArgumentException('Only pending refund requests can be withdrawn.');
            }

            $req->update(['status' => 'cancelled']);

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $req->tenant_subscription_id,
                'subscription_payment_id' => $req->subscription_payment_id,
                'event_type' => 'refund_withdrawn',
                'amount' => $req->requested_amount,
                'currency' => $req->currency,
                'old_values' => ['status' => 'pending'],
                'new_values' => ['status' => 'cancelled', 'refund_request_uuid' => $req->uuid],
                'triggered_by' => $actorId,
                'created_at' => $now,
            ]);

            return $req->fresh();
        }, 3);

        $this->recordBillingAudit(
            'subscription_refund_withdrawn',
            (int) $tenant->id,
            (int) $withdrawn->tenant_subscription_id,
            $actorId,
            ['refund_request_uuid' => $withdrawn->uuid],
            $ip
        );

        return $withdrawn;
    }

    /**
     * Undo a scheduled end-of-period cancellation before the paid period expires.
     *
     * @return array{subscription: object, already_active: bool}
     */
    public function resumeSubscription(
        Tenant $tenant,
        string $subscriptionUuid,
        ?int $actorId = null,
        ?string $ip = null
    ): array {
        $now = now()->utc();

        $result = DB::transaction(function () use ($tenant, $subscriptionUuid, $actorId, $now) {
            DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->firstOrFail();

            $sub = DB::table('tenant_subscriptions')
                ->where('tenant_id', $tenant->id)
                ->where('uuid', $subscriptionUuid)
                ->lockForUpdate()
                ->first();

            if (! $sub) {
                throw new ModelNotFoundException('Subscription not found for this organization.');
            }

            if (strtolower((string) $sub->status) !== 'active') {
                throw new \InvalidArgumentException('This subscription has already ended. Please purchase a new plan to resubscribe.');
            }

            if (empty($sub->expires_at) || Carbon::parse($sub->expires_at)->utc()->lte($now)) {
                throw new \InvalidArgumentException('This subscription has already reached its expiration date. Please resubscribe.');
            }

            if (! (bool) ($sub->cancel_at_period_end ?? false)) {
                return [
                    'subscription' => $sub,
                    'already_active' => true,
                ];
            }

            DB::table('tenant_subscriptions')
                ->where('id', $sub->id)
                ->update([
                    'cancel_at_period_end' => false,
                    'cancel_requested_at' => null,
                    'cancel_requested_by' => null,
                    'cancellation_reason' => null,
                    'cancellation_feedback' => null,
                    'updated_at' => $now,
                ]);

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $sub->id,
                'event_type' => 'subscription_cancel_reversed',
                'old_values' => ['cancel_at_period_end' => true],
                'new_values' => ['cancel_at_period_end' => false],
                'triggered_by' => $actorId,
                'created_at' => $now,
            ]);

            $updated = DB::table('tenant_subscriptions')->where('id', $sub->id)->first();

            return [
                'subscription' => $updated,
                'already_active' => false,
            ];
        }, 3);

        if (! $result['already_active']) {
            app(ModuleEntitlementService::class)->invalidateTenantCache((int) $tenant->id);
            $this->recordBillingAudit(
                'subscription_cancel_reversed',
                (int) $tenant->id,
                (int) $result['subscription']->id,
                $actorId,
                ['expires_at' => $result['subscription']->expires_at],
                $ip
            );
        }

        return $result;
    }

    /**
     * Submit a customer refund request for a verified paid subscription payment within the refund window.
     */
    public function requestRefund(
        Tenant $tenant,
        string $paymentUuid,
        string $reason,
        ?string $details = null,
        string $refundType = 'full',
        ?float $requestedAmount = null,
        ?int $actorId = null,
        ?string $ip = null
    ): SubscriptionRefundRequest {
        $now = now()->utc();
        $windowDays = max(1, (int) config('billing.refund_window_days', 14));

        $refundRequest = DB::transaction(function () use (
            $tenant,
            $paymentUuid,
            $reason,
            $details,
            $refundType,
            $requestedAmount,
            $actorId,
            $now,
            $windowDays
        ) {
            $payment = SubscriptionPayment::query()
                ->where('uuid', $paymentUuid)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw new ModelNotFoundException('Payment receipt not found.');
            }

            $sub = DB::table('tenant_subscriptions')
                ->where('id', $payment->tenant_subscription_id)
                ->where('tenant_id', $tenant->id)
                ->first();

            if (! $sub) {
                throw new ModelNotFoundException('Payment receipt not found for this organization.');
            }

            if (strtolower((string) $payment->status) !== 'paid' || $payment->paid_at === null) {
                throw new \InvalidArgumentException('Only verified paid receipts are eligible for a refund request.');
            }

            $paidAt = Carbon::parse($payment->paid_at)->utc();
            if ($paidAt->copy()->addDays($windowDays)->lt($now)) {
                throw new \InvalidArgumentException(
                    "Refund requests are only eligible within {$windowDays} days of payment. You can still cancel at the end of your billing period."
                );
            }

            $alreadyPending = SubscriptionRefundRequest::query()
                ->where('subscription_payment_id', $payment->id)
                ->where('status', 'pending')
                ->exists();

            if ($alreadyPending) {
                throw new \InvalidArgumentException('A refund request for this payment is already pending review.');
            }

            $paidAmount = (float) ($payment->paid_amount ?? $payment->expected_amount);
            $normalizedType = $refundType === 'partial' ? 'partial' : 'full';
            $amount = $normalizedType === 'partial' && $requestedAmount !== null
                ? round($requestedAmount, 2)
                : round($paidAmount, 2);

            if ($amount <= 0 || $amount > $paidAmount + 0.005) {
                throw new \InvalidArgumentException('Requested refund amount must be greater than zero and cannot exceed the paid amount.');
            }
            if ($amount >= $paidAmount - 0.005) {
                $normalizedType = 'full';
                $amount = round($paidAmount, 2);
            }

            $record = SubscriptionRefundRequest::create([
                'uuid' => (string) Str::uuid(),
                'refund_reference' => 'REF-'.Str::upper(Str::random(8)),
                'tenant_id' => $tenant->id,
                'tenant_subscription_id' => $sub->id,
                'subscription_payment_id' => $payment->id,
                'requested_by' => $actorId,
                'refund_type' => $normalizedType,
                'original_amount' => round($paidAmount, 2),
                'requested_amount' => $amount,
                'refunded_amount' => 0.00,
                'currency' => strtoupper((string) ($payment->paid_currency ?? $payment->expected_currency ?? 'USD')),
                'reason' => $reason,
                'details' => $details !== null && trim($details) !== '' ? trim($details) : null,
                'status' => 'pending',
                'idempotency_key' => 'manual:'.$payment->uuid.':'.Str::random(6),
            ]);

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $sub->id,
                'subscription_payment_id' => $payment->id,
                'event_type' => 'refund_requested',
                'amount' => $amount,
                'currency' => $record->currency,
                'old_values' => ['payment_status' => $payment->status],
                'new_values' => [
                    'refund_request_uuid' => $record->uuid,
                    'refund_type' => $normalizedType,
                    'reason' => $reason,
                ],
                'triggered_by' => $actorId,
                'created_at' => $now,
            ]);

            return $record;
        }, 3);

        $this->recordBillingAudit(
            'subscription_refund_requested',
            (int) $tenant->id,
            (int) $refundRequest->tenant_subscription_id,
            $actorId,
            [
                'refund_request_uuid' => $refundRequest->uuid,
                'refund_type' => $refundRequest->refund_type,
                'requested_amount' => (float) $refundRequest->requested_amount,
                'reason' => $refundRequest->reason,
            ],
            $ip
        );

        return $refundRequest;
    }

    /**
     * Super Admin review (approve full/partial or reject) of a customer refund request.
     */
    public function reviewRefundRequest(
        string $requestUuid,
        bool $approve,
        ?float $approvedAmount,
        ?string $providerReference,
        ?string $adminNotes,
        bool $revokeAccess,
        User $actor,
        ?string $ip = null
    ): SubscriptionRefundRequest {
        $now = now()->utc();
        $tenantIdToInvalidate = null;

        $reviewed = DB::transaction(function () use (
            $requestUuid,
            $approve,
            $approvedAmount,
            $providerReference,
            $adminNotes,
            $revokeAccess,
            $actor,
            $now,
            &$tenantIdToInvalidate
        ) {
            $req = SubscriptionRefundRequest::query()
                ->where('uuid', $requestUuid)
                ->lockForUpdate()
                ->first();

            if (! $req) {
                throw new ModelNotFoundException('Refund request not found.');
            }

            if ($req->status !== 'pending') {
                throw new \InvalidArgumentException('This refund request has already been reviewed.');
            }

            $payment = SubscriptionPayment::query()
                ->where('id', $req->subscription_payment_id)
                ->lockForUpdate()
                ->firstOrFail();

            $sub = DB::table('tenant_subscriptions')
                ->where('id', $req->tenant_subscription_id)
                ->lockForUpdate()
                ->first();

            $cleanNotes = $adminNotes !== null && trim($adminNotes) !== '' ? trim($adminNotes) : null;

            if (! $approve) {
                $req->update([
                    'status' => 'rejected',
                    'admin_notes' => $cleanNotes,
                    'rejection_reason' => $cleanNotes,
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => $now,
                ]);

                SubscriptionBillingEvent::create([
                    'tenant_subscription_id' => $req->tenant_subscription_id,
                    'subscription_payment_id' => $payment->id,
                    'event_type' => 'refund_rejected',
                    'amount' => $req->requested_amount,
                    'currency' => $req->currency,
                    'old_values' => ['status' => 'pending'],
                    'new_values' => [
                        'status' => 'rejected',
                        'refund_request_uuid' => $req->uuid,
                        'admin_notes' => $cleanNotes,
                    ],
                    'triggered_by' => $actor->id,
                    'created_at' => $now,
                ]);

                return $req->fresh();
            }

            $paidAmount = (float) ($payment->paid_amount ?? $payment->expected_amount);
            $finalAmount = $approvedAmount !== null
                ? round($approvedAmount, 2)
                : round((float) $req->requested_amount, 2);

            if ($finalAmount <= 0 || $finalAmount > $paidAmount + 0.005) {
                throw new \InvalidArgumentException('Approved refund amount must be greater than zero and cannot exceed the paid amount.');
            }

            $cleanRef = $providerReference !== null ? trim($providerReference) : '';
            if ($cleanRef === '') {
                throw new \InvalidArgumentException('A provider transfer reference is required to approve a refund.');
            }

            $isFullRefund = $finalAmount >= $paidAmount - 0.005;
            $shouldRevoke = $isFullRefund || $revokeAccess;

            $req->update([
                'status' => 'approved',
                'refund_type' => $isFullRefund ? 'full' : 'partial',
                'approved_amount' => $finalAmount,
                'refunded_amount' => $finalAmount,
                'provider_reference' => $cleanRef,
                'admin_notes' => $cleanNotes,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $now,
                'processed_at' => $now,
                'completed_at' => $now,
            ]);

            if ($isFullRefund) {
                $payment->update(['status' => 'refunded']);
            }

            if ($sub && $shouldRevoke) {
                $this->cancelPaidSubscription($sub, $now);
                $this->recalculateTenantQuotasFromActiveSubscriptions((int) $sub->tenant_id, $now);
                $tenantIdToInvalidate = (int) $sub->tenant_id;
            }

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $req->tenant_subscription_id,
                'subscription_payment_id' => $payment->id,
                'event_type' => 'refund_approved',
                'amount' => $finalAmount,
                'currency' => $req->currency,
                'old_values' => ['status' => 'pending'],
                'new_values' => [
                    'status' => 'approved',
                    'refund_request_uuid' => $req->uuid,
                    'refund_type' => $isFullRefund ? 'full' : 'partial',
                    'approved_amount' => $finalAmount,
                    'provider_reference' => $cleanRef,
                    'access_revoked' => $shouldRevoke,
                ],
                'triggered_by' => $actor->id,
                'created_at' => $now,
            ]);

            return $req->fresh();
        }, 3);

        if ($tenantIdToInvalidate !== null) {
            app(ModuleEntitlementService::class)->invalidateTenantCache($tenantIdToInvalidate);
        }

        $this->recordBillingAudit(
            $approve ? 'subscription_refund_approved' : 'subscription_refund_rejected',
            (int) $reviewed->tenant_id,
            (int) $reviewed->tenant_subscription_id,
            $actor->id,
            [
                'refund_request_uuid' => $reviewed->uuid,
                'status' => $reviewed->status,
                'approved_amount' => $reviewed->approved_amount !== null ? (float) $reviewed->approved_amount : null,
                'provider_reference' => $reviewed->provider_reference,
            ],
            $ip
        );

        return $reviewed;
    }

    /**
     * Super Admin immediate cancellation: revokes this subscription's benefits immediately,
     * preserves other unrelated active subscriptions, restores default plan quotas if none remain,
     * and invalidates Redis caches without deleting any customer data or payment receipts.
     *
     * @return array{subscription: object, quotas: array<string, int>, enabled_modules: array<int, string>}
     */
    public function cancelSubscriptionImmediately(
        string $subscriptionUuid,
        string $reason,
        ?string $feedback,
        User $actor,
        ?string $ip = null
    ): array {
        $now = now()->utc();

        $result = DB::transaction(function () use ($subscriptionUuid, $reason, $feedback, $actor, $now) {
            $sub = DB::table('tenant_subscriptions')
                ->where('uuid', $subscriptionUuid)
                ->lockForUpdate()
                ->first();

            if (! $sub) {
                throw new ModelNotFoundException('Subscription not found.');
            }

            $tenant = DB::table('tenants')->where('id', $sub->tenant_id)->lockForUpdate()->firstOrFail();

            if (! in_array(strtolower((string) $sub->status), ['active', 'past_due'], true)) {
                throw new \InvalidArgumentException('Only active or past-due subscriptions can be cancelled immediately.');
            }

            $oldStatus = (string) $sub->status;
            $oldQuotas = [
                'max_outlets' => (int) ($tenant->max_outlets ?? 1),
                'max_users' => (int) ($tenant->max_users ?? 1),
                'max_registers' => (int) ($tenant->max_registers ?? 0),
            ];

            $cleanFeedback = $feedback !== null && trim($feedback) !== '' ? trim($feedback) : null;

            $updates = [
                'status' => 'cancelled',
                'cancelled_at' => $now,
                'grace_period_ends_at' => null,
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('tenant_subscriptions', 'cancel_at_period_end')) {
                $updates['cancel_at_period_end'] = false;
                $updates['cancel_requested_at'] = $sub->cancel_requested_at ?? $now;
                $updates['cancel_requested_by'] = $actor->id;
                $updates['cancellation_reason'] = $reason;
                $updates['cancellation_feedback'] = $cleanFeedback;
            }

            DB::table('tenant_subscriptions')->where('id', $sub->id)->update($updates);

            $this->rebuildDerivedEntitlementsForTenant((int) $sub->tenant_id, $now);
            $newQuotas = $this->recalculateTenantQuotasFromActiveSubscriptions((int) $sub->tenant_id, $now);

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $sub->id,
                'event_type' => 'subscription_cancelled_immediately',
                'old_values' => [
                    'status' => $oldStatus,
                    'quotas' => $oldQuotas,
                ],
                'new_values' => [
                    'status' => 'cancelled',
                    'cancelled_at' => $now->toIso8601String(),
                    'reason' => $reason,
                    'grace_period_skipped' => true,
                    'quotas' => $newQuotas,
                ],
                'triggered_by' => $actor->id,
                'created_at' => $now,
            ]);

            return [
                'tenant_id' => (int) $sub->tenant_id,
                'subscription' => DB::table('tenant_subscriptions')->where('id', $sub->id)->first(),
                'quotas' => $newQuotas,
            ];
        }, 3);

        $entitlements = app(ModuleEntitlementService::class);
        $entitlements->invalidateTenantCache($result['tenant_id']);
        $enabledModules = $entitlements->getEnabledModulesForTenant($result['tenant_id']);

        $this->recordBillingAudit(
            'subscription_cancelled_immediately',
            $result['tenant_id'],
            (int) $result['subscription']->id,
            $actor->id,
            [
                'reason' => $reason,
                'quotas' => $result['quotas'],
                'enabled_modules_count' => count($enabledModules),
            ],
            $ip
        );

        return [
            'subscription' => $result['subscription'],
            'quotas' => $result['quotas'],
            'enabled_modules' => $enabledModules,
        ];
    }

    /**
     * Recalculate and restore a tenant's effective default plan quotas and entitlements
     * based on remaining active paid subscriptions or the configured default free tier.
     *
     * @return array{quotas: array<string, int>, enabled_modules: array<int, string>}
     */
    public function restoreTenantDefaultPlan(
        int $tenantId,
        ?string $reason,
        User $actor,
        ?string $ip = null
    ): array {
        $now = now()->utc();

        $quotas = DB::transaction(function () use ($tenantId, $now) {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $this->rebuildDerivedEntitlementsForTenant($tenantId, $now);

            return $this->recalculateTenantQuotasFromActiveSubscriptions($tenantId, $now);
        }, 3);

        $entitlements = app(ModuleEntitlementService::class);
        $entitlements->invalidateTenantCache($tenantId);
        $enabledModules = $entitlements->getEnabledModulesForTenant($tenantId);

        $this->recordBillingAudit(
            'tenant_default_plan_restored',
            $tenantId,
            0,
            $actor->id,
            [
                'reason' => $reason ?: 'super_admin_restore_default_plan',
                'quotas' => $quotas,
                'enabled_modules_count' => count($enabledModules),
            ],
            $ip
        );

        return [
            'quotas' => $quotas,
            'enabled_modules' => $enabledModules,
        ];
    }

    /**
     * Recalculate tenant quotas from remaining active subscriptions without deleting any business data.
     *
     * @return array{max_outlets: int, max_registers: int, max_users: int}
     */
    private function recalculateTenantQuotasFromActiveSubscriptions(int $tenantId, Carbon $now): array
    {
        $selectCols = ['id', 'status', 'starts_at', 'expires_at', 'grace_period_ends_at', 'max_outlets', 'max_registers', 'max_users'];
        if (Schema::hasColumn('tenant_subscriptions', 'cancel_at_period_end')) {
            $selectCols[] = 'cancel_at_period_end';
        }

        $activeSubs = DB::table('tenant_subscriptions')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['active', 'past_due'])
            ->get($selectCols);

        $eligible = $activeSubs->filter(fn ($s) => ModuleEntitlementService::isPaidSubscriptionEligible($s, $now));

        if ($eligible->isNotEmpty()) {
            $eligibleIds = $eligible->pluck('id')->map(fn ($id) => (int) $id)->all();
            $bonuses = app(SubscriptionAddonService::class)->getActiveAddonBonuses($tenantId, $eligibleIds, $now);
            $maxOutlets = (int) $eligible->max('max_outlets') + $bonuses['outlet'];
            $maxRegisters = (int) $eligible->max('max_registers') + $bonuses['register'];
            $maxUsers = (int) $eligible->max('max_users') + $bonuses['staff'];
        } else {
            // When no paid subscriptions remain, disable any active add-ons tied to this tenant
            if (Schema::hasTable('tenant_subscription_addons')) {
                DB::table('tenant_subscription_addons')
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->update(['status' => 'expired', 'updated_at' => $now]);
            }
            $freeTier = Schema::hasTable('client_tiers')
                ? DB::table('client_tiers')
                    ->whereIn('code', ['free_personal', 'free'])
                    ->where('is_active', true)
                    ->orderBy('default_max_outlets')
                    ->first()
                : null;
            $maxOutlets = (int) ($freeTier->default_max_outlets ?? 1);
            $maxRegisters = (int) ($freeTier->default_max_registers ?? 0);
            $maxUsers = (int) ($freeTier->default_max_users ?? 1);
        }

        $quotas = [
            'max_outlets' => max(1, $maxOutlets),
            'max_registers' => max(0, $maxRegisters),
            'max_users' => max(1, $maxUsers),
        ];

        $tenantUpdates = array_merge($quotas, ['updated_at' => $now]);
        if (Schema::hasColumn('tenants', 'status_version')) {
            $tenantUpdates['status_version'] = DB::raw('COALESCE(status_version, 0) + 1');
        }

        DB::table('tenants')->where('id', $tenantId)->update($tenantUpdates);

        return $quotas;
    }

    /**
     * Safe audit log wrapper for billing lifecycle events (never logs payment secrets).
     *
     * @param  array<string, mixed>  $metadata
     */
    private function recordBillingAudit(
        string $action,
        int $tenantId,
        int $subscriptionId,
        ?int $actorId,
        array $metadata = [],
        ?string $ip = null
    ): void {
        try {
            if (class_exists(AuditLogController::class)) {
                AuditLogController::log(
                    $action,
                    $actorId,
                    $tenantId,
                    'tenant_subscription',
                    (string) $subscriptionId,
                    $metadata,
                    $ip
                );
            }
        } catch (\Throwable) {
            // Never fail a billing transaction due to secondary audit sink errors
        }
    }

    public function rollOverExpiredTrials(): int
    {
        $now = now();
        $freeTier = DB::table('client_tiers')->where('code', 'free_personal')->where('is_active', true)->first();
        $updated = 0;

        Tenant::query()->where('status', 'trial')->where('trial_ends_at', '<=', $now)->chunkById(100, function ($tenants) use ($now, $freeTier, &$updated) {
            foreach ($tenants as $candidate) {
                $version = DB::transaction(function () use ($candidate, $now, $freeTier) {
                    $tenant = Tenant::query()->whereKey($candidate->id)
                        ->where('status', 'trial')->where('trial_ends_at', '<=', $now)->lockForUpdate()->first();
                    if (! $tenant) {
                        return null;
                    }

                    $version = (int) $tenant->status_version + 1;
                    DB::table('tenants')->where('id', $tenant->id)->update([
                        'status' => 'active',
                        'status_version' => $version,
                        'client_tier' => 'free_personal',
                        'max_outlets' => (int) ($freeTier->default_max_outlets ?? 1),
                        'max_registers' => (int) ($freeTier->default_max_registers ?? 2),
                        'max_users' => (int) ($freeTier->default_max_users ?? 5),
                        'updated_at' => $now,
                    ]);

                    $trials = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)
                        ->where('status', 'trial')->pluck('id');
                    DB::table('tenant_subscriptions')->whereIn('id', $trials)->update([
                        'status' => 'expired',
                        'updated_at' => $now,
                    ]);
                    foreach ($trials as $trialId) {
                        SubscriptionBillingEvent::create([
                            'tenant_subscription_id' => $trialId,
                            'event_type' => 'trial_expired',
                            'old_values' => ['status' => 'trial'],
                            'new_values' => ['status' => 'expired', 'client_tier' => 'free_personal'],
                            'created_at' => $now,
                        ]);
                    }

                    $this->revokePaidEntitlementsForTenant((int) $tenant->id, $now);

                    return $version;
                }, 3);

                if ($version !== null) {
                    app(ModuleEntitlementService::class)->invalidateTenantCache((int) $candidate->id);
                    SharedSecurityStateService::publishTenantStatus((int) $candidate->id, 'active', $version);
                    $updated++;
                }
            }
        });

        return $updated;
    }

    private function releasePromo(SubscriptionPayment $payment): void
    {
        $redemption = PlatformPromoRedemption::where('subscription_payment_id', $payment->id)
            ->where('status', 'reserved')->first();
        if (! $redemption) {
            return;
        }

        $promo = PlatformPromoCode::query()->whereKey($redemption->promo_code_id)->lockForUpdate()->first();
        $redemption->update(['status' => 'released']);
        if ($promo && $promo->times_used > 0) {
            $promo->decrement('times_used');
        }
    }

    private function redeemPromo(SubscriptionPayment $payment, Carbon $now): bool
    {
        $redemption = PlatformPromoRedemption::where('subscription_payment_id', $payment->id)->first();
        if (! $redemption || $redemption->status === 'redeemed') {
            return true;
        }

        if ($redemption->status === 'released') {
            $promo = PlatformPromoCode::query()->whereKey($redemption->promo_code_id)->lockForUpdate()->first();
            if (! $promo || ($promo->max_total_uses !== null && $promo->times_used >= $promo->max_total_uses)
                || PlatformPromoRedemption::where('promo_code_id', $promo->id)->where('tenant_id', $redemption->tenant_id)
                    ->whereIn('status', ['reserved', 'redeemed'])->count() >= $promo->max_uses_per_tenant) {
                return false;
            }

            $promo->increment('times_used');
        }

        $redemption->update(['status' => 'redeemed', 'redeemed_at' => $now]);

        return true;
    }

    private function cancelPaidSubscription(object $subscription, Carbon $now): void
    {
        DB::table('tenants')->where('id', $subscription->tenant_id)->lockForUpdate()->first();
        DB::table('tenant_subscriptions')->where('id', $subscription->id)->update([
            'status' => 'cancelled',
            'cancelled_at' => $now,
            'updated_at' => $now,
        ]);
        $this->rebuildDerivedEntitlementsForTenant((int) $subscription->tenant_id, $now);
    }

    private function rebuildDerivedEntitlementsForTenant(int $tenantId, Carbon $now): void
    {
        $hasTypedSubs = Schema::hasColumn('tenant_subscriptions', 'plan_type')
            && DB::table('tenant_subscriptions')
                ->where('tenant_id', $tenantId)
                ->whereIn('plan_type', ['module', 'family'])
                ->exists();

        if (! $hasTypedSubs) {
            $this->revokePaidEntitlementsForTenant($tenantId, $now);

            return;
        }

        [$paidModules] = app(ModuleEntitlementService::class)->resolveTenantEntitlementsFromDb($tenantId, $now);
        $coreModuleIds = DB::table('platform_modules')
            ->where('is_core', true)
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn ($id) => strtolower((string) $id))
            ->all();

        $allowed = array_values(array_unique(array_merge($paidModules, $coreModuleIds)));

        $deactivateQuery = DB::table('tenant_modules')->where('tenant_id', $tenantId);
        if (! empty($allowed)) {
            $deactivateQuery->whereNotIn('module_id', $allowed);
        }
        $deactivateQuery->update(['is_active' => false, 'updated_at' => $now]);

        foreach ($paidModules as $moduleId) {
            DB::table('tenant_modules')->updateOrInsert(
                ['tenant_id' => $tenantId, 'module_id' => $moduleId],
                fn (bool $exists) => ['is_active' => true, 'activated_at' => $now, 'updated_at' => $now]
                    + ($exists ? [] : ['created_at' => $now])
            );
        }

        DB::table('tenants')
            ->where('id', $tenantId)
            ->update([
                'enabled_modules' => json_encode($allowed),
                'updated_at' => $now,
            ]);
    }

    private function revokePaidEntitlementsForTenant(int $tenantId, Carbon $now): void
    {
        $hasOtherActiveSub = DB::table('tenant_subscriptions')
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($now) {
                $q->where('status', 'past_due')->orWhere(function ($active) use ($now) {
                    $active->where('status', 'active')
                        ->where(fn ($expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', $now));
                });
            })
            ->exists();

        if ($hasOtherActiveSub) {
            return;
        }

        $coreModuleIds = DB::table('platform_modules')
            ->where('is_core', true)
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        $paidQuery = DB::table('tenant_modules')->where('tenant_id', $tenantId);
        if (! empty($coreModuleIds)) {
            $paidQuery->whereNotIn('module_id', $coreModuleIds);
        }
        $paidQuery->update(['is_active' => false, 'updated_at' => $now]);

        DB::table('tenants')
            ->where('id', $tenantId)
            ->update([
                'enabled_modules' => json_encode(array_values($coreModuleIds)),
                'updated_at' => $now,
            ]);
    }

    public function reviewOrder(SubscriptionPayment $payment, bool $approve, ?string $reason, int $actorId): object
    {
        // The caller holds the payment lock throughout the review transaction.
        if ($payment->applied_at !== null) {
            throw ValidationException::withMessages(['status' => 'This order was already applied.']);
        }
        $now = now();
        if ($approve) {
            if (! $this->redeemPromo($payment, $now)) {
                throw ValidationException::withMessages(['status' => 'Promo reservation is no longer available.']);
            }
        } else {
            $this->releasePromo($payment);
        }

        // Match reconciliation's tenant-then-subscription lock order.
        $tenantId = DB::table('tenant_subscriptions')->where('id', $payment->tenant_subscription_id)->value('tenant_id');
        $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first(['id']);
        abort_unless($tenant, 422, 'Missing subscription tenant.');
        $sub = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)
            ->where('id', $payment->tenant_subscription_id)->lockForUpdate()->first();
        abort_unless($sub, 422, 'Missing subscription.');
        $old = ['payment_status' => $payment->status, 'subscription_status' => $sub->status];
        if ($approve) {
            $payment->update(['status' => 'paid', 'paid_at' => $now, 'verified_at' => $now, 'applied_at' => $now,
                'paid_amount' => $payment->paid_amount ?? $payment->expected_amount,
                'paid_currency' => $payment->paid_currency ?? $payment->expected_currency]);
            $activatedAddons = app(SubscriptionAddonService::class)->activateAddonsForPayment($payment, $now);
            if ($activatedAddons > 0) {
                $this->recalculateTenantQuotasFromActiveSubscriptions((int) $sub->tenant_id, $now);
            } else {
                $this->activateSubscriptionAndEntitlements($sub, $now, $actorId);
            }
            DB::afterCommit(fn () => app(ModuleEntitlementService::class)->invalidateTenantCache($sub->tenant_id));
        } else {
            $payment->status = 'rejected';
            if (Schema::hasColumn('subscription_payments', 'notes')) {
                $payment->notes = $reason;
            }
            $payment->save();

            if (Schema::hasTable('subscription_payment_items') && Schema::hasTable('tenant_subscription_addons')) {
                $addonIds = DB::table('subscription_payment_items')
                    ->where('subscription_payment_id', $payment->id)
                    ->where('item_type', 'addon')
                    ->whereNotNull('tenant_subscription_addon_id')
                    ->pluck('tenant_subscription_addon_id')
                    ->all();
                if (! empty($addonIds)) {
                    DB::table('tenant_subscription_addons')
                        ->whereIn('id', $addonIds)
                        ->where('status', 'pending')
                        ->update([
                            'status' => 'cancelled',
                            'cancelled_at' => $now,
                            'updated_at' => $now,
                        ]);
                }
            }
        }
        $sub = DB::table('tenant_subscriptions')->find($sub->id);
        if (Schema::hasTable('subscription_billing_events')) {
            $event = [
                'tenant_subscription_id' => $sub->id,
                'event_type' => $approve ? 'manual_payment_approved' : 'manual_payment_rejected',
                'old_values' => json_encode($old, JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['payment_status' => $payment->status, 'subscription_status' => $sub->status,
                    'expires_at' => $sub->expires_at, 'reason' => $reason], JSON_THROW_ON_ERROR),
                'triggered_by' => $actorId, 'created_at' => $now,
            ];
            if (Schema::hasColumn('subscription_billing_events', 'subscription_payment_id')) {
                $event['subscription_payment_id'] = $payment->id;
            }
            DB::table('subscription_billing_events')->insert($event);
        }

        return $sub;
    }

    private function activateSubscriptionAndEntitlements(object $sub, Carbon $now, ?int $actorId = null): void
    {
        $nowUtc = $now->copy()->utc();
        $tenant = DB::table('tenants')->where('id', $sub->tenant_id)->lockForUpdate()->first();
        $lockedSub = DB::table('tenant_subscriptions')->where('id', $sub->id)->lockForUpdate()->first() ?? $sub;

        $planRow = ! empty($lockedSub->plan_id)
            ? DB::table('subscription_plans')->where('id', $lockedSub->plan_id)->first()
            : null;
        $planType = in_array($lockedSub->plan_type ?? null, ['module', 'family'], true)
            ? (string) $lockedSub->plan_type
            : (in_array($planRow->plan_type ?? null, ['module', 'family'], true) ? (string) $planRow->plan_type : null);
        $graceDays = (int) ($planRow->grace_period_days ?? 14);

        if ($planType === 'module' || $planType === 'family') {
            $scheduledFutureStart = $lockedSub->status === 'pending'
                && ! empty($lockedSub->starts_at)
                && Carbon::parse($lockedSub->starts_at)->utc()->gt($nowUtc);
            $isProratedUpgrade = $planType === 'family'
                && is_string($lockedSub->notes ?? null)
                && str_starts_with((string) $lockedSub->notes, 'prorated_upgrade:');

            $priorSameScopeExpiry = null;
            if ($planType === 'family' && ! $isProratedUpgrade) {
                $priorSameScopeExpiry = DB::table('tenant_subscriptions')
                    ->where('tenant_id', $lockedSub->tenant_id)
                    ->where('plan_type', 'family')
                    ->where('id', '!=', $lockedSub->id)
                    ->whereIn('status', ['active', 'past_due'])
                    ->max('expires_at');
            } elseif ($planType === 'module' && Schema::hasTable('subscription_entitlements')) {
                $modIds = DB::table('subscription_entitlements')
                    ->where('tenant_subscription_id', $lockedSub->id)
                    ->pluck('module_id')
                    ->all();
                if (! empty($modIds)) {
                    $priorSameScopeExpiry = DB::table('tenant_subscriptions as ts')
                        ->join('subscription_entitlements as se', 'se.tenant_subscription_id', '=', 'ts.id')
                        ->where('ts.tenant_id', $lockedSub->tenant_id)
                        ->where('ts.plan_type', 'module')
                        ->where('ts.id', '!=', $lockedSub->id)
                        ->whereIn('se.module_id', $modIds)
                        ->whereIn('ts.status', ['active', 'past_due'])
                        ->max('ts.expires_at');
                }
            }

            if ($scheduledFutureStart) {
                // Scheduled downgrade or Family-after-module switch: starts when current paid term ends
                $base = Carbon::parse($lockedSub->starts_at)->utc();
                $startsAt = $base->copy();
            } elseif ($isProratedUpgrade) {
                // Prorated Family upgrade (e.g., Starter $190 -> Business $390, paid $200 net):
                // activate upgraded plan for 1 full billing cycle starting now (do not stack 24 months)
                $base = $nowUtc->copy();
                $startsAt = $nowUtc->copy();
            } elseif (! empty($lockedSub->expires_at) && Carbon::parse($lockedSub->expires_at)->utc()->gt($nowUtc)) {
                // Same-plan early renewal: extend expiration from paid-through date
                $base = Carbon::parse($lockedSub->expires_at)->utc();
                $startsAt = ! empty($lockedSub->starts_at) ? Carbon::parse($lockedSub->starts_at)->utc() : $nowUtc;
            } elseif ($priorSameScopeExpiry && Carbon::parse($priorSameScopeExpiry)->utc()->gt($nowUtc)) {
                // Same-tier cycle switch without proration: preserve remaining paid time
                $base = Carbon::parse($priorSameScopeExpiry)->utc();
                $startsAt = ! empty($lockedSub->starts_at) ? Carbon::parse($lockedSub->starts_at)->utc() : $nowUtc;
            } else {
                // First payment or late renewal: start from verified payment time
                $base = $nowUtc->copy();
                $startsAt = ! empty($lockedSub->starts_at) ? Carbon::parse($lockedSub->starts_at)->utc() : $nowUtc;
            }

            $endsAt = match (strtolower((string) $lockedSub->billing_cycle)) {
                'yearly', 'annual' => $base->copy()->addYearNoOverflow(),
                'quarterly' => $base->copy()->addMonthsNoOverflow(3),
                'weekly' => $base->copy()->addWeek(),
                default => $base->copy()->addMonthNoOverflow(),
            };
            $graceEndsAt = $endsAt->copy()->addDays($graceDays);

            // Supersede prior subscriptions of the exact same scope (never cancel active Family plan on scheduled future downgrade!)
            if ($planType === 'family' && ! $scheduledFutureStart) {
                DB::table('tenant_subscriptions')
                    ->where('tenant_id', $lockedSub->tenant_id)
                    ->where('plan_type', 'family')
                    ->where('id', '!=', $lockedSub->id)
                    ->whereIn('status', ['active', 'past_due', 'suspended'])
                    ->update([
                        'status' => 'cancelled',
                        'cancelled_at' => $nowUtc,
                        'updated_at' => $nowUtc,
                    ]);
            } elseif ($planType === 'module' && Schema::hasTable('subscription_entitlements')) {
                $modIds = DB::table('subscription_entitlements')
                    ->where('tenant_subscription_id', $lockedSub->id)
                    ->pluck('module_id')
                    ->all();
                if (! empty($modIds)) {
                    $priorIds = DB::table('tenant_subscriptions as ts')
                        ->join('subscription_entitlements as se', 'se.tenant_subscription_id', '=', 'ts.id')
                        ->where('ts.tenant_id', $lockedSub->tenant_id)
                        ->where('ts.plan_type', 'module')
                        ->where('ts.id', '!=', $lockedSub->id)
                        ->whereIn('se.module_id', $modIds)
                        ->whereIn('ts.status', ['active', 'past_due', 'suspended'])
                        ->pluck('ts.id')
                        ->all();
                    if (! empty($priorIds)) {
                        DB::table('tenant_subscriptions')
                            ->whereIn('id', $priorIds)
                            ->update([
                                'status' => 'cancelled',
                                'cancelled_at' => $nowUtc,
                                'updated_at' => $nowUtc,
                            ]);
                    }
                }
            }

            $subUpdates = [
                'status' => 'active',
                'starts_at' => $startsAt,
                'expires_at' => $endsAt,
                'grace_period_ends_at' => $graceEndsAt,
                'cancelled_at' => null,
                'updated_at' => $nowUtc,
            ];
            if (Schema::hasColumn('tenant_subscriptions', 'cancel_at_period_end')) {
                $subUpdates['cancel_at_period_end'] = false;
                $subUpdates['cancel_requested_at'] = null;
                $subUpdates['cancel_requested_by'] = null;
                $subUpdates['cancellation_reason'] = null;
                $subUpdates['cancellation_feedback'] = null;
            }
            if (Schema::hasColumn('tenant_subscriptions', 'suspended_at')) {
                $subUpdates['suspended_at'] = null;
            }
            if (Schema::hasColumn('tenant_subscriptions', 'plan_type')) {
                $subUpdates['plan_type'] = $planType;
            }

            $hadPriorCancelled = DB::table('tenant_subscriptions')
                ->where('tenant_id', $lockedSub->tenant_id)
                ->where('id', '!=', $lockedSub->id)
                ->where('status', 'cancelled')
                ->when($planType !== null, fn ($q) => $q->where('plan_type', $planType))
                ->exists();

            DB::table('tenant_subscriptions')->where('id', $lockedSub->id)->update($subUpdates);

            if ($hadPriorCancelled) {
                SubscriptionBillingEvent::create([
                    'tenant_subscription_id' => $lockedSub->id,
                    'event_type' => 'subscription_resubscribed',
                    'amount' => $lockedSub->agreed_price ?? 0,
                    'currency' => $lockedSub->currency ?? 'USD',
                    'old_values' => ['prior_status' => 'cancelled'],
                    'new_values' => [
                        'status' => 'active',
                        'plan_name' => $lockedSub->plan_name,
                        'expires_at' => $endsAt->toIso8601String(),
                    ],
                    'created_at' => $nowUtc,
                ]);
            }

            $tenantUpdates = [
                'max_outlets' => max((int) ($tenant->max_outlets ?? 0), (int) ($lockedSub->max_outlets ?? 5)),
                'max_registers' => max((int) ($tenant->max_registers ?? 0), (int) ($lockedSub->max_registers ?? 10)),
                'max_users' => max((int) ($tenant->max_users ?? 0), (int) ($lockedSub->max_users ?? 25)),
                'updated_at' => $nowUtc,
            ];
            if (in_array($tenant?->status, ['trial', 'expired'], true)) {
                $tenantUpdates['status'] = 'active';
                $tenantUpdates['status_version'] = (int) $tenant->status_version + 1;
                DB::afterCommit(fn () => SharedSecurityStateService::publishTenantStatus((int) $tenant->id, 'active', $tenantUpdates['status_version']));
            }
            DB::table('tenants')->where('id', $lockedSub->tenant_id)->update($tenantUpdates);

            $this->rebuildDerivedEntitlementsForTenant((int) $lockedSub->tenant_id, $nowUtc);

            return;
        }

        $base = $nowUtc->copy();
        if ($actorId !== null) {
            $previous = DB::table('tenant_subscriptions')->where('tenant_id', $lockedSub->tenant_id)
                ->whereNull('plan_type')
                ->whereIn('status', ['active', 'trial'])
                ->selectRaw("MAX(expires_at) AS paid_until, MAX(CASE WHEN status = 'trial' THEN trial_ends_at END) AS trial_until")
                ->first();
            foreach ([$previous->paid_until, $previous->trial_until, $lockedSub->expires_at, $lockedSub->trial_ends_at] as $expiry) {
                if ($expiry && Carbon::parse($expiry)->gt($base)) {
                    $base = Carbon::parse($expiry);
                }
            }
        }
        $endsAt = match (strtolower((string) $lockedSub->billing_cycle)) {
            'yearly', 'annual' => $base->copy()->addYearNoOverflow(),
            'quarterly' => $base->copy()->addMonthsNoOverflow(3),
            'weekly' => $base->copy()->addWeek(),
            default => $base->copy()->addMonthNoOverflow(),
        };

        // Supersede any prior legacy active/trial/past_due subscriptions for this tenant when switching legacy plans
        $supersedeQuery = DB::table('tenant_subscriptions')
            ->where('tenant_id', $lockedSub->tenant_id)
            ->where('id', '!=', $lockedSub->id)
            ->whereIn('status', ['active', 'trial', 'past_due']);
        if (Schema::hasColumn('tenant_subscriptions', 'plan_type')) {
            $supersedeQuery->whereNull('plan_type');
        }
        $supersedeQuery->update([
            'status' => 'cancelled',
            'cancelled_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        DB::table('tenant_subscriptions')
            ->where('id', $lockedSub->id)
            ->update([
                'status' => 'active',
                'starts_at' => $lockedSub->starts_at ?? $nowUtc,
                'cancelled_at' => null,
                'expires_at' => $endsAt,
                'grace_period_ends_at' => $endsAt->copy()->addDays($graceDays),
                'updated_at' => $nowUtc,
            ]);

        $entitlements = is_string($lockedSub->entitlements_json ?? null)
            ? (json_decode($lockedSub->entitlements_json, true) ?: [])
            : [];
        if ($lockedSub->entitlements_json === null && $lockedSub->plan_id) {
            $entitlements = DB::table('subscription_plan_modules')->where('plan_id', $lockedSub->plan_id)->pluck('module_id')->all();
        }
        $entitlements = array_values(array_unique(array_map('strtolower', $entitlements)));

        $planFeatures = $planRow && is_string($planRow->features_json ?? null)
            ? (json_decode($planRow->features_json, true) ?: [])
            : [];
        $resolvedTier = (string) ($planFeatures['tier_code'] ?? $planRow->slug ?? $lockedSub->plan_name ?? '');

        $tenantUpdates = [
            'max_outlets' => (int) ($lockedSub->max_outlets ?? 5),
            'max_registers' => (int) ($lockedSub->max_registers ?? 10),
            'max_users' => (int) ($lockedSub->max_users ?? 25),
            'enabled_modules' => json_encode($entitlements),
            'updated_at' => $nowUtc,
        ];
        if (in_array($tenant?->status, ['trial', 'expired'], true)) {
            $tenantUpdates['status'] = 'active';
            $tenantUpdates['status_version'] = (int) $tenant->status_version + 1;
            DB::afterCommit(fn () => SharedSecurityStateService::publishTenantStatus((int) $tenant->id, 'active', $tenantUpdates['status_version']));
        }
        if ($resolvedTier !== '') {
            $tenantUpdates['client_tier'] = $resolvedTier;
        }
        DB::table('tenants')->where('id', $lockedSub->tenant_id)->update($tenantUpdates);

        $coreModules = DB::table('platform_modules')->where('is_core', true)->pluck('id')->all();
        DB::table('tenant_modules')->where('tenant_id', $lockedSub->tenant_id)
            ->whereNotIn('module_id', array_merge($entitlements, $coreModules))
            ->update(['is_active' => false, 'updated_at' => $nowUtc]);

        foreach ($entitlements as $moduleId) {
            DB::table('tenant_modules')->updateOrInsert(
                ['tenant_id' => $lockedSub->tenant_id, 'module_id' => $moduleId],
                fn (bool $exists) => ['is_active' => true, 'activated_at' => $nowUtc, 'updated_at' => $nowUtc]
                    + ($exists ? [] : ['created_at' => $nowUtc]) + ($actorId ? ['activated_by' => $actorId] : [])
            );
        }
    }

    /**
     * Classify a Family plan transition (upgrade with prorated unused credit vs. scheduled downgrade)
     * using normalized monthly rates and unused time on the active Family contract.
     *
     * @return array{change_type: string, proration_credit_cents: int}
     */
    private function evaluateFamilyTransition(
        object $existingFamilySub,
        object $targetPlan,
        string $targetCycle,
        int $targetPriceCents,
        string $targetCurrency,
        Carbon $now
    ): array {
        $existingCurrency = strtoupper((string) ($existingFamilySub->currency ?? 'USD'));
        $existingPlan = ! empty($existingFamilySub->plan_id)
            ? DB::table('subscription_plans')->where('id', $existingFamilySub->plan_id)->first()
            : null;

        $existingPaidCents = (int) round(((float) ($existingFamilySub->agreed_price ?? $existingFamilySub->price ?? 0)) * 100);
        $existingMonthlyCents = $this->normalizeMonthlyPriceCents(
            $existingPlan ? (float) ($existingPlan->price_monthly ?? 0) : null,
            $existingPlan ? (float) ($existingPlan->price_annual ?? 0) : null,
            $existingPaidCents,
            (string) ($existingFamilySub->billing_cycle ?? 'monthly')
        );
        $targetMonthlyCents = $this->normalizeMonthlyPriceCents(
            isset($targetPlan->price_monthly) ? (float) $targetPlan->price_monthly : null,
            isset($targetPlan->price_annual) ? (float) $targetPlan->price_annual : null,
            $targetPriceCents,
            $targetCycle
        );

        // Upgrade: higher tier value (or same tier with higher price)
        if ($targetMonthlyCents > $existingMonthlyCents) {
            $creditCents = 0;
            if ($existingCurrency === strtoupper($targetCurrency) && $existingPaidCents > 0) {
                $startsAt = ! empty($existingFamilySub->starts_at)
                    ? Carbon::parse($existingFamilySub->starts_at)->utc()
                    : Carbon::parse($existingFamilySub->created_at ?? $now)->utc();
                $expiresAt = Carbon::parse($existingFamilySub->expires_at)->utc();

                $totalSeconds = max(1, $startsAt->diffInSeconds($expiresAt, false));
                $remainingSeconds = max(0, $now->diffInSeconds($expiresAt, false));
                $remainingRatio = min(1.0, max(0.0, $remainingSeconds / $totalSeconds));
                $creditCents = min($targetPriceCents, (int) round($existingPaidCents * $remainingRatio));
            }

            return [
                'change_type' => 'upgrade',
                'proration_credit_cents' => $creditCents,
            ];
        }

        // Downgrade: lower tier value -> schedule at current expiration
        if ($targetMonthlyCents < $existingMonthlyCents) {
            return [
                'change_type' => 'downgrade',
                'proration_credit_cents' => 0,
            ];
        }

        return [
            'change_type' => 'switch',
            'proration_credit_cents' => 0,
        ];
    }

    private function normalizeMonthlyPriceCents(
        ?float $planMonthly,
        ?float $planAnnual,
        int $cyclePriceCents,
        string $billingCycle
    ): int {
        if ($planMonthly !== null && $planMonthly > 0) {
            return (int) round($planMonthly * 100);
        }
        if ($planAnnual !== null && $planAnnual > 0) {
            return (int) round(($planAnnual / 12) * 100);
        }

        return match (strtolower($billingCycle)) {
            'yearly', 'annual' => (int) round($cyclePriceCents / 12),
            'quarterly' => (int) round($cyclePriceCents / 3),
            default => $cyclePriceCents,
        };
    }
}
