<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\SubscriptionBillingEvent;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Billing\SubscriptionPaymentWebhookEvent;
use App\Models\Organization\Tenant;
use App\Models\System\PlatformDeliveryLog;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Services\ModuleEntitlementService;
use App\Services\PasskeyService;
use App\Services\UserAuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PlatformBillingController extends Controller
{
    public function __construct(
        protected PlatformSubscriptionPaymentService $billingService
    ) {}

    /**
     * List active platform payment providers available for tenant checkout (public metadata only).
     * GET /api/v1/billing/providers
     */
    public function listTenantProviders(): JsonResponse
    {
        $providers = PaymentProviderAccount::where('is_active', true)
            ->orderByDesc('id')
            ->get()
            ->filter(fn (PaymentProviderAccount $account) => $this->billingService->allowsProvider($account))
            ->map(fn (PaymentProviderAccount $account) => [
                'id' => (int) $account->id,
                'uuid' => (string) $account->uuid,
                'name' => (string) $account->name,
                'provider' => (string) $account->provider,
                'environment' => (string) $account->environment,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => $providers,
        ]);
    }

    /**
     * View current subscriptions, live tenant usage and the latest subscription's billing history.
     * GET /api/v1/billing/subscription
     */
    public function showSubscription(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);

        $subscription = DB::table('tenant_subscriptions')
            ->where('tenant_id', (int) $tenantId)
            ->orderByDesc('id')
            ->first();

        $payments = $subscription
            ? SubscriptionPayment::where('tenant_subscription_id', $subscription->id)
                ->orderByDesc('id')
                ->limit(25)
                ->get()
            : collect();

        $events = $subscription
            ? SubscriptionBillingEvent::where('tenant_subscription_id', $subscription->id)
                ->orderByDesc('id')
                ->limit(25)
                ->get()
            : collect();

        $outletsUsed = Schema::hasTable('outlets')
            ? (int) DB::table('outlets')->where('tenant_id', (int) $tenantId)->count()
            : 0;
        $staffUsed = 0;
        if (Schema::hasTable('tenant_users')) {
            $staffUsed = (int) DB::table('tenant_users')
                ->where('tenant_id', (int) $tenantId)
                ->where('status', 'active')
                ->count();
        } elseif (Schema::hasTable('users') && Schema::hasColumn('users', 'tenant_id')) {
            $staffUsed = (int) DB::table('users')
                ->where('tenant_id', (int) $tenantId)
                ->where('is_active', true)
                ->count();
        }
        $enabledModulesCount = Schema::hasTable('tenant_modules')
            ? (int) DB::table('tenant_modules')->where('tenant_id', (int) $tenantId)->where('is_active', true)->count()
            : 0;

        $effectiveSubscription = DB::table('tenant_subscriptions')
            ->where('tenant_id', (int) $tenantId)
            ->whereIn('status', ['active', 'past_due'])
            ->orderByDesc('id')
            ->first();

        $usage = [
            'outlets_used' => $outletsUsed,
            'max_outlets' => (int) ($tenant?->max_outlets ?? $effectiveSubscription?->max_outlets ?? 1),
            'staff_used' => $staffUsed,
            'max_staff' => (int) ($tenant?->max_users ?? $effectiveSubscription?->max_users ?? 5),
            'max_registers' => (int) ($tenant?->max_registers ?? $effectiveSubscription?->max_registers ?? 2),
            'enabled_modules_count' => $enabledModulesCount,
        ];

        $pendingLimits = ($subscription && ($subscription->status ?? null) === 'pending')
            ? [
                'max_outlets' => (int) ($subscription->max_outlets ?? $usage['max_outlets']),
                'max_staff' => (int) ($subscription->max_users ?? $usage['max_staff']),
                'max_registers' => (int) ($subscription->max_registers ?? $usage['max_registers']),
            ]
            : null;

        $subscriptions = $this->currentSubscriptions((int) $tenantId);

        return response()->json([
            'success' => true,
            'data' => [
                'subscription' => $subscription,
                'subscriptions' => $subscriptions,
                'module_access' => $this->moduleAccessMatrix((int) $tenantId, $subscriptions),
                'payments' => $payments,
                'billing_events' => $events,
                'usage' => $usage,
                'pending_limits' => $pendingLimits,
            ],
        ]);
    }

    /**
     * Staff-accessible module entitlement matrix without financial/payment history.
     * GET /api/v1/billing/entitlements
     */
    public function showEntitlements(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $subscriptions = $this->currentSubscriptions((int) $tenantId);

        return response()->json([
            'success' => true,
            'data' => [
                'module_access' => $this->moduleAccessMatrix((int) $tenantId, $subscriptions),
            ],
        ]);
    }

    private function currentSubscriptions(int $tenantId): array
    {
        $subscriptions = DB::table('tenant_subscriptions')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['active', 'past_due', 'pending', 'suspended'])
            ->orderByDesc('id')
            ->get([
                'id', 'uuid', 'plan_id', 'plan_name', 'plan_type', 'status', 'billing_cycle',
                'starts_at', 'expires_at', 'grace_period_ends_at', 'suspended_at', 'entitlements_json',
            ]);

        $moduleSubscriptionIds = $subscriptions->where('plan_type', 'module')->pluck('id');
        $entitlements = $moduleSubscriptionIds->isEmpty() ? collect() : DB::table('subscription_entitlements')
            ->whereIn('tenant_subscription_id', $moduleSubscriptionIds)
            ->orderBy('module_id')
            ->get(['tenant_subscription_id', 'module_id'])
            ->groupBy('tenant_subscription_id');

        foreach ($subscriptions as $subscription) {
            // Family coverage is dynamic and has no fixed module assignments.
            $subscription->module_ids = match ($subscription->plan_type) {
                'module' => $entitlements->get($subscription->id, collect())->pluck('module_id')->all(),
                'family' => [],
                default => json_decode((string) $subscription->entitlements_json, true) ?: [],
            };
            unset($subscription->entitlements_json);
        }

        return $subscriptions->all();
    }

    /**
     * Build a per-module access matrix (Module Plan vs Family Plan) for the billing UI.
     *
     * @param  array<int, object>  $subscriptions
     * @return array<int, array<string, mixed>>
     */
    private function moduleAccessMatrix(int $tenantId, array $subscriptions): array
    {
        if (! Schema::hasTable('platform_modules')) {
            return [];
        }

        $now = now()->utc();
        $enabledModules = app(ModuleEntitlementService::class)->getEnabledModulesForTenant($tenantId);
        $enabledLookup = array_flip($enabledModules);

        $eligibleFamilySub = null;
        $eligibleModuleSubs = [];

        foreach ($subscriptions as $sub) {
            if (! ModuleEntitlementService::isPaidSubscriptionEligible($sub, $now)) {
                continue;
            }
            if (($sub->plan_type ?? null) === 'family' && $eligibleFamilySub === null) {
                $eligibleFamilySub = $sub;
            } elseif (($sub->plan_type ?? null) === 'module') {
                foreach ($sub->module_ids ?? [] as $modId) {
                    $key = strtolower((string) $modId);
                    if (! isset($eligibleModuleSubs[$key])) {
                        $eligibleModuleSubs[$key] = $sub;
                    }
                }
            }
        }

        $paidModules = DB::table('platform_modules')
            ->where('is_active', true)
            ->where('is_core', false)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'category', 'icon', 'href']);

        $matrix = [];
        foreach ($paidModules as $module) {
            $moduleId = strtolower((string) $module->id);
            $isEntitled = isset($enabledLookup[$moduleId]);
            $moduleSub = $eligibleModuleSubs[$moduleId] ?? null;

            if ($isEntitled && $moduleSub !== null) {
                $unlocked = true;
                $source = 'module';
                $status = (string) $moduleSub->status;
                $expiresAt = $moduleSub->expires_at;
                $graceEndsAt = $moduleSub->grace_period_ends_at;
            } elseif ($isEntitled && $eligibleFamilySub !== null) {
                $unlocked = true;
                $source = 'family';
                $status = (string) $eligibleFamilySub->status;
                $expiresAt = $eligibleFamilySub->expires_at;
                $graceEndsAt = $eligibleFamilySub->grace_period_ends_at;
            } elseif ($isEntitled) {
                $unlocked = true;
                $source = 'legacy';
                $status = 'active';
                $expiresAt = null;
                $graceEndsAt = null;
            } else {
                $unlocked = false;
                $source = 'locked';
                $status = 'locked';
                $expiresAt = null;
                $graceEndsAt = null;
            }

            $matrix[] = [
                'module_id' => $moduleId,
                'name' => (string) $module->name,
                'category' => (string) ($module->category ?? ''),
                'unlocked' => $unlocked,
                'access_source' => $source,
                'covered_by_family' => true,
                'status' => $status,
                'expires_at' => $expiresAt,
                'grace_period_ends_at' => $graceEndsAt,
            ];
        }

        return $matrix;
    }

    /**
     * Initiate a CodeBridge plan subscription checkout (pending payment; server sets price & currency).
     * POST /api/v1/billing/checkout
     */
    public function initiateCheckout(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $validated = $request->validate([
            'plan_id' => ['required', 'integer'],
            'provider_account_id' => ['required', 'integer'],
            'promo_code' => ['nullable', 'string', 'max:50'],
            'billing_cycle' => ['nullable', 'in:monthly,annual'],
            'module_id' => ['nullable', 'string', 'max:64'],
            'schedule_after_existing' => ['nullable', 'boolean'],
        ]);

        $tenant = Tenant::find((int) $tenantId);
        $provider = PaymentProviderAccount::where('id', (int) $validated['provider_account_id'])
            ->where('is_active', true)
            ->first();

        if (! $tenant || ! $provider) {
            return response()->json(['success' => false, 'message' => 'Tenant or active payment provider not found.'], 404);
        }

        try {
            $checkout = $this->billingService->initiateCheckout(
                tenant: $tenant,
                planId: (int) $validated['plan_id'],
                providerAccount: $provider,
                actorId: $request->user()?->id,
                promoCode: $validated['promo_code'] ?? null,
                billingCycle: $validated['billing_cycle'] ?? null,
                moduleId: $validated['module_id'] ?? null,
                scheduleAfterExisting: (bool) ($validated['schedule_after_existing'] ?? false)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Checkout initiated. Complete payment with the provider to activate access.',
            'data' => [
                'tenant_subscription_id' => $checkout['tenant_subscription_id'],
                'payment' => $checkout['payment'],
            ],
        ], 201);
    }

    /**
     * List platform subscription payments for the active tenant.
     * GET /api/v1/billing/payments
     */
    public function listPayments(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $payments = SubscriptionPayment::query()
            ->whereHas('tenantSubscription', fn ($q) => $q->where('tenant_id', (int) $tenantId))
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json(['success' => true, 'data' => $payments]);
    }

    /**
     * Receive and verify an incoming payment provider webhook.
     * POST /api/v1/billing/webhooks/{providerUuid}
     */
    public function handleProviderWebhook(Request $request, string $providerUuid): JsonResponse
    {
        $provider = PaymentProviderAccount::where('uuid', $providerUuid)
            ->where('is_active', true)
            ->first();

        if (! $provider) {
            return response()->json(['success' => false, 'message' => 'Provider account not found.'], 404);
        }

        $rawBody = $request->getContent();
        $signature = $request->header('X-Signature') ?? $request->header('X-Webhook-Signature');

        if (! $this->billingService->verifyWebhookSignature($provider, $rawBody, $signature)) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_WEBHOOK_SIGNATURE',
                'message' => 'Webhook signature verification failed.',
            ], 401);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['success' => false, 'message' => 'Invalid JSON webhook payload.'], 400);
        }

        $eventId = $payload['event_id'] ?? null;
        $eventType = $payload['event_type'] ?? 'payment.update';

        if (! is_string($eventId) || trim($eventId) === '' || mb_strlen($eventId) > 100) {
            return response()->json(['success' => false, 'message' => 'event_id is required.'], 422);
        }
        if (! is_string($eventType) || trim($eventType) === '' || mb_strlen($eventType) > 100) {
            return response()->json(['success' => false, 'message' => 'event_type must be a non-empty string of up to 100 characters.'], 422);
        }

        $startedAt = microtime(true);
        $result = $this->billingService->processWebhookEvent(
            providerAccount: $provider,
            eventId: $eventId,
            eventType: $eventType,
            payload: $payload,
            signature: $signature
        );
        $latencyMs = (int) max(1, round((microtime(true) - $startedAt) * 1000));

        try {
            $webhookEvent = SubscriptionPaymentWebhookEvent::where('provider_account_id', $provider->id)
                ->where('event_id', $eventId)
                ->first();
            $failed = $webhookEvent?->status === 'rejected';
            $deliveryKey = "webhook:{$provider->id}:{$eventId}";

            PlatformDeliveryLog::updateOrCreate(
                ['idempotency_key' => mb_strlen($deliveryKey) <= 120 ? $deliveryKey : 'webhook:'.hash('sha256', $deliveryKey)],
                [
                    'direction' => 'inbound',
                    'provider' => (string) $provider->provider,
                    'event_type' => $eventType,
                    'status' => $failed ? 'failed' : 'delivered',
                    'attempts' => (int) ($webhookEvent?->attempts ?? 1),
                    'latency_ms' => $latencyMs,
                    'http_status' => 200,
                    'destination_masked' => "provider:{$provider->uuid}",
                    'sanitized_payload' => $this->billingService->paymentEventFields($payload),
                    'last_error' => $failed ? $webhookEvent->error_message : null,
                    'source_table' => 'subscription_payment_webhook_events',
                    'source_id' => $webhookEvent?->id,
                    'request_id' => $request->header('X-Request-ID'),
                    'trace_id' => $request->header('X-Trace-ID'),
                ]
            );
        } catch (\Throwable) {
            // Never block webhook ACK on secondary log persistence
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    /**
     * List configured platform payment provider accounts (secrets hidden).
     * GET /api/v1/super-admin/billing/providers
     */
    public function listProviders(Request $request): JsonResponse
    {
        if (! UserAuthorizationService::hasPlatformPermission($request->user(), 'platform.billing.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform billing authorization required.'], 403);
        }

        $providers = PaymentProviderAccount::orderByDesc('id')->get();

        return response()->json(['success' => true, 'data' => $providers]);
    }

    /**
     * Create a platform payment provider account with encrypted credentials.
     * POST /api/v1/super-admin/billing/providers
     */
    public function storeProvider(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($actor)) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform super admin authorization required.'], 403);
        }

        if ($denied = $this->requireFreshBillingReauth($request, $actor)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', 'string', 'max:50'],
            'merchant_id' => ['required', 'string', 'max:100'],
            'environment' => ['required', 'in:sandbox,production'],
            'api_base_url' => ['required', 'url', 'max:255'],
            'api_key' => ['required', 'string', 'min:8'],
        ]);

        $providerName = strtolower($validated['provider']);
        if ($providerName === 'simulated' && ($validated['environment'] !== 'sandbox' || ! $this->billingService->allowsSimulation())) {
            return response()->json(['success' => false, 'message' => 'Simulated billing providers require an enabled test environment and sandbox account.'], 422);
        }

        $account = PaymentProviderAccount::create([
            'name' => $validated['name'],
            'provider' => $providerName,
            'merchant_id' => $validated['merchant_id'],
            'environment' => $validated['environment'],
            'api_base_url' => $validated['api_base_url'],
            'api_key_encrypted' => Crypt::encryptString($validated['api_key']),
            'is_active' => true,
        ]);

        if ($request->user() && class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $request->user()->id,
                $request->user()->name ?? $request->user()->email ?? 'super_admin',
                'billing.provider_created',
                'billing',
                $request->ip(),
                ['provider_uuid' => $account->uuid, 'provider' => $account->provider, 'environment' => $account->environment]
            );
        }

        return response()->json(['success' => true, 'data' => $account], 201);
    }

    public function updateProvider(Request $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($actor)) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform super admin authorization required.'], 403);
        }

        if ($denied = $this->requireFreshBillingReauth($request, $actor)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'api_key' => ['sometimes', 'required', 'string', 'min:8'],
        ]);
        $account = PaymentProviderAccount::where('uuid', $uuid)->first();
        if (! $account) {
            return response()->json(['success' => false, 'message' => 'Provider account not found.'], 404);
        }

        $fields = array_keys($validated);
        if (isset($validated['api_key'])) {
            $validated['api_key_encrypted'] = Crypt::encryptString($validated['api_key']);
            unset($validated['api_key']);
        }
        $account->update($validated);

        AuditLogController::log($actor->id, $actor->name ?? $actor->email, 'billing.provider_updated', 'billing', $request->ip(), [
            'provider_uuid' => $account->uuid,
            'fields' => $fields,
        ]);

        return response()->json(['success' => true, 'data' => $account]);
    }

    /**
     * Super-admin manual payment status override with mandatory audit reason.
     * POST /api/v1/super-admin/billing/payments/{uuid}/override
     */
    public function overridePayment(Request $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformPermission($actor, 'platform.billing.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform billing authorization required.'], 403);
        }

        if ($denied = $this->requireFreshBillingReauth($request, $actor)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', 'in:paid,failed,expired,refunded,reversed'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $payment = SubscriptionPayment::where('uuid', $uuid)->first();
        if (! $payment) {
            return response()->json(['success' => false, 'message' => 'Payment not found.'], 404);
        }

        $result = $this->billingService->manualOverridePayment(
            payment: $payment,
            targetStatus: $validated['status'],
            reason: $validated['reason'],
            actor: $request->user(),
            ip: $request->ip()
        );

        return response()->json(['success' => true, 'data' => $result]);
    }

    private function requireFreshBillingReauth(Request $request, $actor): ?JsonResponse
    {
        $passkeyService = app(PasskeyService::class);
        $sessionId = $passkeyService->resolveSessionId($request, $actor);
        $grantToken = (string) ($request->input('grant_token') ?? $request->header('X-Grant-Token') ?? $request->header('X-Reauth-Token') ?? '');

        if ($grantToken === '' || ! $passkeyService->consumeReauthGrantToken($actor, $sessionId, $grantToken, 'billing_admin')) {
            return response()->json([
                'success' => false,
                'code' => 'REAUTHENTICATION_REQUIRED',
                'message' => 'Fresh step-up reauthentication is required for privileged billing operations.',
            ], 403);
        }

        return null;
    }
}
