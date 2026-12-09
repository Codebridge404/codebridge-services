<?php

namespace App\Services\Billing;

use App\Http\Controllers\Security\AuditLogController;
use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\PlatformPromoCode;
use App\Models\Billing\PlatformPromoRedemption;
use App\Models\Billing\SubscriptionBillingEvent;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Billing\SubscriptionPaymentWebhookEvent;
use App\Models\Organization\Tenant;
use App\Services\ModuleEntitlementService;
use App\Services\NotificationInboxService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    /**
     * Verify HMAC-SHA256 webhook signature against the decrypted provider API key.
     */
    public function verifyWebhookSignature(PaymentProviderAccount $account, string $rawPayload, ?string $signature): bool
    {
        if (! $signature || trim($signature) === '') {
            return false;
        }

        try {
            $secret = Crypt::decryptString($account->api_key_encrypted);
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
        ?string $promoCode = null
    ): array {
        $plan = DB::table('subscription_plans')
            ->where('id', $planId)
            ->where('is_active', true)
            ->first();

        if (! $plan) {
            throw new \InvalidArgumentException('Selected subscription plan is not available.');
        }

        if (! $providerAccount->is_active) {
            throw new \InvalidArgumentException('Selected payment provider account is inactive.');
        }

        $planModules = DB::table('subscription_plan_modules')
            ->where('plan_id', $plan->id)
            ->pluck('module_id')
            ->values()
            ->all();

        return DB::transaction(function () use ($tenant, $plan, $planModules, $providerAccount, $actorId, $promoCode) {
            $now = now();
            $basePriceCents = (int) round(((float) ($plan->price ?? 0)) * 100);
            $planCurrency = strtoupper((string) ($plan->currency ?? 'USD'));
            $discountCents = 0;
            $promo = null;

            if ($promoCode !== null && trim($promoCode) !== '') {
                $normalizedCode = strtoupper(trim($promoCode));
                $promo = PlatformPromoCode::where('code', $normalizedCode)->lockForUpdate()->first();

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
                        ->whereIn('status', ['active', 'past_due', 'expired', 'cancelled'])
                        ->exists();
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

            $subId = DB::table('tenant_subscriptions')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'promo_code_id' => $promo?->id,
                'plan_name' => $plan->slug ?? $plan->name,
                'status' => 'pending',
                'billing_cycle' => $plan->billing_cycle ?? 'monthly',
                'agreed_price' => $finalPrice,
                'discount_amount' => $discountAmount,
                'price' => $finalPrice,
                'currency' => $planCurrency,
                'entitlements_json' => json_encode($planModules),
                'max_outlets' => (int) ($plan->max_outlets ?? $tenant->max_outlets ?? 5),
                'max_registers' => (int) ($plan->max_registers ?? $tenant->max_registers ?? 10),
                'max_users' => (int) ($plan->max_users ?? $tenant->max_users ?? 25),
                'starts_at' => null,
                'expires_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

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
                    'promo_code' => $promo?->code,
                    'discount_amount' => $promo ? $discountAmount : null,
                ], fn ($v) => $v !== null),
                'triggered_by' => $actorId,
                'created_at' => $now,
            ]);

            return [
                'tenant_subscription_id' => $subId,
                'payment' => $payment,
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
        $result = DB::transaction(function () use ($providerAccount, $eventId, $eventType, $payload, $signature) {
            $existingEvent = SubscriptionPaymentWebhookEvent::where('provider_account_id', $providerAccount->id)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();

            if ($existingEvent && in_array($existingEvent->status, ['processed', 'ignored_duplicate'], true)) {
                return [
                    'status' => 'duplicate',
                    'applied' => false,
                    'reason' => 'Webhook event already processed.',
                ];
            }

            $webhookEvent = $existingEvent ?: SubscriptionPaymentWebhookEvent::create([
                'provider_account_id' => $providerAccount->id,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'payload' => $payload,
                'signature' => $signature ? hash('sha256', $signature) : null,
                'status' => 'pending',
                'attempts' => 0,
            ]);

            $webhookEvent->increment('attempts');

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
                if ($wasApplied) {
                    $sub = DB::table('tenant_subscriptions')->where('id', $payment->tenant_subscription_id)->first();
                    if ($sub) {
                        $tenantIdForRevoke = (int) $sub->tenant_id;
                        DB::table('tenant_subscriptions')
                            ->where('id', $sub->id)
                            ->update(['status' => 'cancelled', 'cancelled_at' => $now, 'updated_at' => $now]);
                        $this->revokePaidEntitlementsForTenant($tenantIdForRevoke, $now);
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

            $paidAmount = isset($payload['paid_amount']) ? (float) $payload['paid_amount'] : null;
            $paidCurrency = strtoupper((string) ($payload['paid_currency'] ?? ''));
            $expectedCents = (int) round(((float) $payment->expected_amount) * 100);
            $paidCents = $paidAmount !== null ? (int) round($paidAmount * 100) : -1;

            if ($paidCents !== $expectedCents || $paidCurrency !== strtoupper((string) $payment->expected_currency)) {
                $payment->update([
                    'status' => 'mismatch',
                    'paid_amount' => $paidAmount,
                    'paid_currency' => $paidCurrency ?: null,
                    'tran_id' => $tranId !== '' ? $tranId : $payment->tran_id,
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
                $this->activateSubscriptionAndEntitlements($sub, $now);
            }

            PlatformPromoRedemption::where('subscription_payment_id', $payment->id)
                ->where('status', 'reserved')
                ->update([
                    'status' => 'redeemed',
                    'redeemed_at' => $now,
                ]);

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
        });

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
        $oldStatus = (string) $payment->status;
        $now = now();

        $tenantId = DB::transaction(function () use ($payment, $targetStatus, $reason, $actor, $oldStatus, $now) {
            $locked = SubscriptionPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

            $updates = ['status' => $targetStatus];
            if ($targetStatus === 'paid' && $locked->applied_at === null) {
                $updates['paid_amount'] = $locked->expected_amount;
                $updates['paid_currency'] = $locked->expected_currency;
                $updates['paid_at'] = $now;
                $updates['verified_at'] = $now;
                $updates['applied_at'] = $now;
            }
            $locked->update($updates);

            $sub = DB::table('tenant_subscriptions')->where('id', $locked->tenant_subscription_id)->first();
            if ($sub && $targetStatus === 'paid') {
                $this->activateSubscriptionAndEntitlements($sub, $now);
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

            return $sub ? (int) $sub->tenant_id : null;
        });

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
    public function reconcilePendingAndExpired(int $graceDays = 7): array
    {
        $now = now();
        $expiredPayments = 0;
        $pastDue = 0;
        $suspended = 0;

        // 1. Expire stale pending payments past expires_at
        $stalePayments = SubscriptionPayment::where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->get();

        foreach ($stalePayments as $payment) {
            DB::transaction(function () use ($payment, $now, &$expiredPayments) {
                $locked = SubscriptionPayment::where('id', $payment->id)->lockForUpdate()->first();
                if (! $locked || $locked->status !== 'pending') {
                    return;
                }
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

        // 2. Move active/trial subscriptions past expires_at into past_due (grace window)
        $newlyPastDue = DB::table('tenant_subscriptions')
            ->whereIn('status', ['active', 'trial'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->get();

        foreach ($newlyPastDue as $sub) {
            DB::table('tenant_subscriptions')
                ->where('id', $sub->id)
                ->update(['status' => 'past_due', 'updated_at' => $now]);
            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $sub->id,
                'event_type' => 'subscription_past_due',
                'old_values' => ['status' => $sub->status],
                'new_values' => ['status' => 'past_due'],
                'created_at' => $now,
            ]);
            $pastDue++;
        }

        // 3. Suspend past_due subscriptions past graceDays without deleting customer data
        $graceCutoff = $now->copy()->subDays($graceDays);
        $toSuspend = DB::table('tenant_subscriptions')
            ->where('status', 'past_due')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $graceCutoff)
            ->get();

        foreach ($toSuspend as $sub) {
            DB::table('tenant_subscriptions')
                ->where('id', $sub->id)
                ->update(['status' => 'suspended', 'updated_at' => $now]);
            $this->revokePaidEntitlementsForTenant((int) $sub->tenant_id, $now);
            app(ModuleEntitlementService::class)->invalidateTenantCache((int) $sub->tenant_id);
            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $sub->id,
                'event_type' => 'subscription_suspended',
                'old_values' => ['status' => 'past_due'],
                'new_values' => ['status' => 'suspended', 'entitlements_revoked' => true],
                'created_at' => $now,
            ]);
            $suspended++;
        }

        return [
            'expired_payments' => $expiredPayments,
            'past_due' => $pastDue,
            'suspended' => $suspended,
        ];
    }

    private function revokePaidEntitlementsForTenant(int $tenantId, Carbon $now): void
    {
        $hasOtherActiveSub = DB::table('tenant_subscriptions')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->where(function ($q) use ($now) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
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

    private function activateSubscriptionAndEntitlements(object $sub, Carbon $now): void
    {
        $endsAt = ($sub->billing_cycle === 'annual' || $sub->billing_cycle === 'yearly')
            ? $now->copy()->addYear()
            : $now->copy()->addMonth();

        // Supersede any prior active/trial/past_due subscriptions for this tenant when switching plans
        DB::table('tenant_subscriptions')
            ->where('tenant_id', $sub->tenant_id)
            ->where('id', '!=', $sub->id)
            ->whereIn('status', ['active', 'trial', 'past_due'])
            ->update([
                'status' => 'cancelled',
                'cancelled_at' => $now,
                'updated_at' => $now,
            ]);

        DB::table('tenant_subscriptions')
            ->where('id', $sub->id)
            ->update([
                'status' => 'active',
                'starts_at' => $now,
                'expires_at' => $endsAt,
                'updated_at' => $now,
            ]);

        $entitlements = is_string($sub->entitlements_json ?? null)
            ? (json_decode($sub->entitlements_json, true) ?: [])
            : [];

        $planRow = ! empty($sub->plan_id)
            ? DB::table('subscription_plans')->where('id', $sub->plan_id)->first()
            : null;
        $planFeatures = $planRow && is_string($planRow->features_json ?? null)
            ? (json_decode($planRow->features_json, true) ?: [])
            : [];
        $resolvedTier = (string) ($planFeatures['tier_code'] ?? $planRow->slug ?? $sub->plan_name ?? '');

        $tenantUpdates = [
            'status' => 'active',
            'max_outlets' => (int) ($sub->max_outlets ?? 5),
            'max_registers' => (int) ($sub->max_registers ?? 10),
            'max_users' => (int) ($sub->max_users ?? 25),
            'updated_at' => $now,
        ];
        if ($resolvedTier !== '') {
            $tenantUpdates['client_tier'] = $resolvedTier;
        }
        if (! empty($entitlements)) {
            $tenantUpdates['enabled_modules'] = json_encode(array_values(array_unique($entitlements)));
        }

        DB::table('tenants')->where('id', $sub->tenant_id)->update($tenantUpdates);

        if (! empty($entitlements)) {
            $normalizedEntitlements = array_values(array_unique(array_map(
                fn ($m) => strtolower((string) $m),
                $entitlements
            )));

            try {
                $coreModules = DB::table('platform_modules')
                    ->where('is_core', true)
                    ->pluck('id')
                    ->map(fn ($id) => strtolower((string) $id))
                    ->all();
                $keepModules = array_values(array_unique(array_merge($normalizedEntitlements, $coreModules)));

                DB::table('tenant_modules')
                    ->where('tenant_id', $sub->tenant_id)
                    ->whereNotIn('module_id', $keepModules)
                    ->update(['is_active' => false, 'updated_at' => $now]);
            } catch (\Throwable) {
                // platform_modules may be absent in minimal schemas
            }

            foreach ($normalizedEntitlements as $moduleId) {
                DB::table('tenant_modules')->updateOrInsert(
                    ['tenant_id' => $sub->tenant_id, 'module_id' => $moduleId],
                    ['is_active' => true, 'activated_at' => $now, 'updated_at' => $now, 'created_at' => $now]
                );
            }
        }
    }
}
