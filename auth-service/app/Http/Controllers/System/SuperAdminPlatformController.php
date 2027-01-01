<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: BE-14 / BE-15 / BE-20 / BE-26 / BE-27 / BE-28 / BE-40 - SuperAdmin Platform Operations Suite
 */

namespace App\Http\Controllers\System;

use App\Console\Commands\RunAllTenantsBackupCommand;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Http\Middleware\RequirePlatformAdmin;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Organization\TenantSubscription;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Support\SchemaGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SuperAdminPlatformController extends Controller
{
    private const REVIEWABLE_PAYMENT_STATUSES = [
        'pending',
        'awaiting_verification',
        'submitted',
        'review',
    ];

    // -------------------------------------------------------------------------
    // BE #14: Platform Payment Gateway Integration (payment_provider_accounts)
    // -------------------------------------------------------------------------

    private function validateGatewayUrl(string $provider, string $url): void
    {
        $hosts = match ($provider) {
            'stripe' => ['api.stripe.com'],
            'bakong_khqr' => ['api-bakong.nbc.gov.kh', 'sit-api-bakong.nbc.gov.kh'],
            default => [],
        };
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || ! in_array(strtolower($parts['host'] ?? ''), $hosts, true)
            || ($parts['port'] ?? 443) !== 443 || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || isset($parts['query']) || str_contains($url, '\\')) {
            throw ValidationException::withMessages(['api_base_url' => 'Use the HTTPS API host for this provider.']);
        }
    }

    private function formatMaskedGateway(PaymentProviderAccount $account): array
    {
        return [
            'id' => (int) $account->id,
            'uuid' => (string) $account->uuid,
            'name' => (string) $account->name,
            'provider' => (string) $account->provider,
            'merchant_id' => (string) $account->merchant_id,
            'environment' => (string) $account->environment,
            'api_base_url' => (string) $account->api_base_url,
            'is_active' => (bool) $account->is_active,
            'has_api_key' => filled($account->api_key_encrypted),
            'api_key_masked' => filled($account->api_key_encrypted) ? '••••••••' : null,
            'has_webhook_secret' => filled($account->webhook_secret_encrypted),
            'webhook_secret_masked' => filled($account->webhook_secret_encrypted) ? '••••••••' : null,
            'has_rsa_public_key' => filled($account->rsa_public_key),
            'created_at' => $account->created_at?->toIso8601String(),
            'updated_at' => $account->updated_at?->toIso8601String(),
        ];
    }

    /**
     * GET /api/v1/super-admin/gateways
     */
    public function listGateways(): JsonResponse
    {
        $gateways = PaymentProviderAccount::query()
            ->orderByDesc('id')
            ->get()
            ->map(fn (PaymentProviderAccount $acc) => $this->formatMaskedGateway($acc))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $gateways,
        ]);
    }

    /**
     * POST /api/v1/super-admin/gateways
     */
    public function storeGateway(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', 'string', Rule::in(['bakong_khqr', 'stripe'])],
            'merchant_id' => ['required', 'string', 'max:100'],
            'environment' => ['sometimes', 'in:sandbox,production'],
            'api_base_url' => ['required', 'url', 'max:255'],
            'api_key' => ['required', 'string', 'min:8', 'max:2000'],
            'webhook_secret' => ['nullable', 'string', 'min:8', 'max:2000'],
            'rsa_public_key' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $this->validateGatewayUrl($validated['provider'], $validated['api_base_url']);
        $account = PaymentProviderAccount::create([
            'uuid' => (string) Str::uuid(),
            'name' => $validated['name'],
            'provider' => strtolower($validated['provider']),
            'merchant_id' => $validated['merchant_id'],
            'environment' => $validated['environment'] ?? 'sandbox',
            'api_base_url' => $validated['api_base_url'],
            'api_key_encrypted' => Crypt::encryptString($validated['api_key']),
            'rsa_public_key' => $validated['rsa_public_key'] ?? null,
            'webhook_secret_encrypted' => ! empty($validated['webhook_secret'])
                ? Crypt::encryptString($validated['webhook_secret'])
                : null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        $actor = $request->user();
        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.gateway_created',
            'billing',
            $request->ip(),
            [
                'gateway_id' => $account->id,
                'gateway_uuid' => $account->uuid,
                'provider' => $account->provider,
                'environment' => $account->environment,
            ],
            platform: true
        );

        return response()->json([
            'success' => true,
            'message' => 'Payment gateway configured.',
            'data' => $this->formatMaskedGateway($account),
        ], 201);
    }

    /**
     * PUT /api/v1/super-admin/gateways[/{id}]
     */
    public function updateGateway(Request $request, string $id): JsonResponse
    {
        $account = ctype_digit($id)
            ? PaymentProviderAccount::find((int) $id)
            : PaymentProviderAccount::where('uuid', $id)->first();

        if (! $account) {
            return response()->json([
                'success' => false,
                'message' => 'Payment gateway not found.',
            ], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'provider' => ['sometimes', 'required', 'string', Rule::in(['bakong_khqr', 'stripe'])],
            'merchant_id' => ['sometimes', 'required', 'string', 'max:100'],
            'environment' => ['sometimes', 'required', 'in:sandbox,production'],
            'api_base_url' => ['sometimes', 'required', 'url', 'max:255'],
            'api_key' => ['sometimes', 'required', 'string', 'min:8', 'max:2000'],
            'webhook_secret' => ['nullable', 'string', 'min:8', 'max:2000'],
            'rsa_public_key' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $this->validateGatewayUrl($validated['provider'] ?? $account->provider, $validated['api_base_url'] ?? $account->api_base_url);
        $changedFields = array_keys($validated);
        $updates = [];

        foreach (['name', 'merchant_id', 'environment', 'api_base_url', 'rsa_public_key', 'is_active'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updates[$field] = $validated[$field];
            }
        }
        if (isset($validated['provider'])) {
            $updates['provider'] = strtolower($validated['provider']);
        }
        if (isset($validated['api_key'])) {
            $updates['api_key_encrypted'] = Crypt::encryptString($validated['api_key']);
        }
        if (array_key_exists('webhook_secret', $validated) && ! empty($validated['webhook_secret'])) {
            $updates['webhook_secret_encrypted'] = Crypt::encryptString($validated['webhook_secret']);
        }

        $account->update($updates);

        $actor = $request->user();
        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.gateway_updated',
            'billing',
            $request->ip(),
            [
                'gateway_id' => $account->id,
                'gateway_uuid' => $account->uuid,
                'provider' => $account->provider,
                'fields' => $changedFields,
            ],
            platform: true
        );

        return response()->json([
            'success' => true,
            'message' => 'Payment gateway updated.',
            'data' => $this->formatMaskedGateway($account->fresh()),
        ]);
    }

    // -------------------------------------------------------------------------
    // BE #15: Cross-Tenant SaaS Financial Telemetry
    // -------------------------------------------------------------------------

    /**
     * GET /api/v1/super-admin/analytics/revenue
     */
    public function revenueAnalytics(): JsonResponse
    {
        $cutoff = now()->subDays(30);

        // Keep currencies separate. No authoritative platform exchange rate is available.
        $amounts = [];
        $subscribers = [];
        $unknownCycles = 0;
        foreach (DB::table('tenant_subscriptions')->where('status', 'active')->cursor() as $sub) {
            $ccy = strtoupper($sub->currency);
            $amounts[$ccy] ??= [];
            $subscribers[$ccy][$sub->tenant_id] = true;
            $price = (float) $sub->agreed_price ?: (float) $sub->price;
            $monthly = match (strtolower($sub->billing_cycle)) {
                'monthly' => $price,
                'yearly', 'annual' => $price / 12,
                'quarterly' => $price / 3,
                'weekly' => $price * 52 / 12,
                default => null,
            };
            if ($monthly === null) {
                $unknownCycles++;

                continue;
            }
            $amounts[$ccy]['mrr'] = ($amounts[$ccy]['mrr'] ?? 0) + $monthly;
        }
        foreach (DB::table('subscription_payments')->whereIn('status', ['paid', 'completed'])->where('paid_at', '>=', $cutoff)
            ->selectRaw('COALESCE(paid_currency, expected_currency) AS currency, SUM(COALESCE(paid_amount, expected_amount)) AS amount')
            ->groupByRaw('COALESCE(paid_currency, expected_currency)')->get() as $payment) {
            $amounts[strtoupper($payment->currency)]['total_collected_30d'] = round($payment->amount, 2);
        }
        foreach (DB::table('subscription_payments')->whereIn('status', self::REVIEWABLE_PAYMENT_STATUSES)
            ->groupBy('expected_currency')->selectRaw('expected_currency, SUM(expected_amount) AS amount')->get() as $payment) {
            $amounts[strtoupper($payment->expected_currency)]['pending_orders_amount'] = round($payment->amount, 2);
        }
        $currency = isset($amounts['USD']) ? 'USD' : (array_key_first($amounts) ?? 'USD');
        foreach (['USD', 'KHR'] as $requiredCcy) {
            $amounts[$requiredCcy] ??= [];
        }
        foreach ($amounts as $code => $values) {
            $mrr = $values['mrr'] ?? 0;
            $count = count($subscribers[$code] ?? []);
            $amounts[$code] = ['mrr' => round($mrr, 2), 'arr' => round($mrr * 12, 2),
                'arpu' => $count ? round($mrr / $count, 2) : 0, 'active_subscribers' => $count]
                + $values + ['pending_orders_amount' => 0, 'total_collected_30d' => 0];
        }
        $activeSubscribers = DB::table('tenant_subscriptions')->where('status', 'active')->distinct()->count('tenant_id');
        $trialSubscribers = DB::table('tenant_subscriptions')->where('status', 'trial')->distinct()->count('tenant_id');
        $churnedSubscribers = DB::table('tenant_subscriptions as old')
            ->whereIn('old.status', ['cancelled', 'expired'])
            ->whereRaw('COALESCE(old.cancelled_at, old.expires_at, old.updated_at) BETWEEN ? AND ?', [$cutoff, now()])
            ->whereNotExists(fn ($q) => $q->from('tenant_subscriptions as current_sub')
                ->whereColumn('current_sub.tenant_id', 'old.tenant_id')
                ->whereIn('current_sub.status', ['active', 'trial', 'past_due']))
            ->where(function ($q) {
                $q->whereExists(fn ($paid) => $paid->from('subscription_payments as p')
                    ->whereColumn('p.tenant_subscription_id', 'old.id')->whereIn('p.status', ['paid', 'completed']))
                    ->orWhere(fn ($legacy) => $legacy->whereNull('old.trial_ends_at')
                        ->whereRaw('COALESCE(NULLIF(old.agreed_price, 0), old.price, 0) > 0'));
            })->distinct()->count('old.tenant_id');
        $denominator = $activeSubscribers + $churnedSubscribers;
        $churnRatePct = $denominator ? round(100 * $churnedSubscribers / $denominator, 2) : 0;
        $totals = $amounts[$currency];

        $reauthSince = now()->subHours(24);
        $reauthGrants24h = DB::table('audit_logs')
            ->where('created_at', '>=', $reauthSince)
            ->where('action', 'like', '%reauth%')
            ->count();
        $reauthDenials24h = DB::table('security_events')
            ->where('occurred_at', '>=', $reauthSince)
            ->where('rule_code', 'like', '%REAUTH%')
            ->count();

        $protectedActionsCount = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array(RequirePlatformAdmin::class.':reauth', $route->gatherMiddleware(), true))
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'mrr' => $totals['mrr'],
                'arr' => $totals['arr'],
                'arpu' => $totals['arpu'],
                'active_subscribers' => $activeSubscribers,
                'trial_subscribers' => $trialSubscribers,
                'churned_subscribers' => $churnedSubscribers,
                'churn_rate_pct' => $churnRatePct,
                'total_collected_30d' => $totals['total_collected_30d'],
                'pending_orders_amount' => $totals['pending_orders_amount'],
                'currency' => $currency,
                'by_currency' => $amounts,
                'unknown_billing_cycles' => $unknownCycles,
                'reauth_telemetry' => [
                    'protected_actions_count' => $protectedActionsCount,
                    'reauth_grants_24h' => $reauthGrants24h,
                    'reauth_denials_24h' => $reauthDenials24h,
                ],
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // BE #26: Tenant Health Score & Churn Risk Radar
    // -------------------------------------------------------------------------

    /**
     * GET /api/v1/super-admin/analytics/tenant-health
     */
    public function tenantHealth(): JsonResponse
    {
        $cutoff30d = now()->subDays(30);
        $tenants = DB::table('tenants')
            ->select(['id', 'uuid', 'name', 'slug', 'status', 'client_tier', 'trial_ends_at', 'created_at'])
            ->orderBy('id')
            ->get();

        $activeUsersByTenant = Schema::hasTable('tenant_users')
            ? DB::table('tenant_users')
                ->where('status', 'active')
                ->selectRaw('tenant_id, COUNT(*) as total')
                ->groupBy('tenant_id')
                ->pluck('total', 'tenant_id')
            : collect();

        $outletsByTenant = Schema::hasTable('outlets')
            ? DB::table('outlets')
                ->where('is_active', true)
                ->selectRaw('tenant_id, COUNT(*) as total')
                ->groupBy('tenant_id')
                ->pluck('total', 'tenant_id')
            : collect();

        $lastLoginByTenant = Schema::hasTable('user_sessions')
            ? DB::table('user_sessions')
                ->whereNotNull('tenant_id')
                ->selectRaw('tenant_id, MAX(COALESCE(last_seen_at, created_at)) as last_login')
                ->groupBy('tenant_id')
                ->pluck('last_login', 'tenant_id')
            : collect();

        // A personal token without a tenant binding cannot prove workspace activity.
        if (Schema::hasColumn('personal_access_tokens', 'tenant_id') && Schema::hasTable('tenant_users')) {
            $fallback = DB::table('personal_access_tokens as pat')
                ->join('tenant_users as tu', fn ($join) => $join->on('pat.tokenable_id', 'tu.user_id')->on('pat.tenant_id', 'tu.tenant_id'))
                ->where('tu.status', 'active')->whereIn('pat.tokenable_type', ['App\\Models\\Auth\\User', 'App\\Models\\User', 'user'])
                ->groupBy('tu.tenant_id')->selectRaw('tu.tenant_id, MAX(pat.last_used_at) as last_login')->pluck('last_login', 'tenant_id');
            $lastLoginByTenant = $lastLoginByTenant->union($fallback);
        }

        $failedPaymentsByTenant = (Schema::hasTable('subscription_payments') && Schema::hasTable('tenant_subscriptions'))
            ? DB::table('subscription_payments as sp')
                ->join('tenant_subscriptions as ts', 'sp.tenant_subscription_id', '=', 'ts.id')
                ->whereIn('sp.status', ['failed', 'rejected'])
                ->where('sp.updated_at', '>=', $cutoff30d)
                ->selectRaw('ts.tenant_id, COUNT(*) as total')
                ->groupBy('ts.tenant_id')
                ->pluck('total', 'ts.tenant_id')
            : collect();

        $latestSubsByTenant = Schema::hasTable('tenant_subscriptions')
            ? TenantSubscription::preferred()
                ->select(['id', 'tenant_id', 'plan_name', 'status', 'expires_at', 'billing_cycle'])->toBase()
                ->get()
                ->unique('tenant_id')
                ->keyBy('tenant_id')
            : collect();

        $items = [];
        $healthyCount = 0;
        $atRiskCount = 0;
        $criticalCount = 0;
        $scoreSum = 0;

        foreach ($tenants as $tenant) {
            $tid = (int) $tenant->id;
            $activeUsers = (int) ($activeUsersByTenant[$tid] ?? 0);
            $outletsCount = (int) ($outletsByTenant[$tid] ?? 0);
            $failedPayments30d = (int) ($failedPaymentsByTenant[$tid] ?? 0);
            $sub = $latestSubsByTenant[$tid] ?? null;

            $lastLoginRaw = $lastLoginByTenant[$tid] ?? null;
            $lastLoginAt = $lastLoginRaw ? Carbon::parse($lastLoginRaw) : null;

            $score = 100;
            $reasons = [];

            if (in_array(strtolower((string) $tenant->status), ['suspended', 'inactive', 'disabled'], true)) {
                $score -= 45;
                $reasons[] = 'Tenant account is suspended or inactive.';
            }

            if (! $sub) {
                $score -= 25;
                $reasons[] = 'No subscription record found.';
            } else {
                $subStatus = strtolower((string) $sub->status);
                if (in_array($subStatus, ['expired', 'cancelled'], true)) {
                    $score -= 40;
                    $reasons[] = "Subscription is {$subStatus}.";
                } elseif ($subStatus === 'past_due') {
                    $score -= 25;
                    $reasons[] = 'Subscription is past due.';
                } elseif ($subStatus === 'trial' && ! empty($sub->expires_at)) {
                    $exp = Carbon::parse($sub->expires_at);
                    if ($exp->isPast() || $exp->diffInDays(now(), true) <= 3) {
                        $score -= 15;
                        $reasons[] = 'Trial expires within 3 days or has elapsed.';
                    }
                }
            }

            if ($failedPayments30d > 0) {
                $score -= min(30, $failedPayments30d * 15);
                $reasons[] = "{$failedPayments30d} failed/rejected payment(s) in the last 30 days.";
            }

            if ($activeUsers === 0) {
                $score -= 20;
                $reasons[] = 'No active users in workspace.';
            }

            if ($outletsCount === 0) {
                $score -= 10;
                $reasons[] = 'No active outlets configured.';
            }

            if (! $lastLoginAt) {
                $score -= 15;
                $reasons[] = 'No recorded login sessions.';
            } elseif ($lastLoginAt->lt(now()->subDays(30))) {
                $score -= 15;
                $reasons[] = 'No login activity in over 30 days.';
            } elseif ($lastLoginAt->lt(now()->subDays(14))) {
                $score -= 5;
                $reasons[] = 'No login activity in the last 14 days.';
            }

            $score = max(0, min(100, $score));
            $riskBand = $score >= 75 ? 'healthy' : ($score >= 45 ? 'at_risk' : 'critical');

            if ($riskBand === 'healthy') {
                $healthyCount++;
            } elseif ($riskBand === 'at_risk') {
                $atRiskCount++;
            } else {
                $criticalCount++;
            }
            $scoreSum += $score;

            $items[] = [
                'tenant_id' => $tid,
                'tenant_uuid' => $tenant->uuid,
                'tenant_name' => $tenant->name,
                'tenant_slug' => $tenant->slug,
                'tenant_status' => $tenant->status,
                'client_tier' => $tenant->client_tier,
                'subscription_status' => $sub?->status,
                'plan_name' => $sub?->plan_name,
                'subscription_expires_at' => $sub?->expires_at,
                'active_users' => $activeUsers,
                'outlets_count' => $outletsCount,
                'last_login_at' => $lastLoginAt?->toIso8601String(),
                'failed_payments_30d' => $failedPayments30d,
                'health_score' => $score,
                'risk_band' => $riskBand,
                'reasons' => $reasons,
            ];
        }

        usort($items, fn (array $a, array $b) => $a['health_score'] <=> $b['health_score']);
        $totalTenants = count($items);

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => [
                    'total_tenants' => $totalTenants,
                    'healthy_count' => $healthyCount,
                    'at_risk_count' => $atRiskCount,
                    'critical_count' => $criticalCount,
                    'avg_health_score' => $totalTenants > 0 ? round($scoreSum / $totalTenants, 1) : 0.0,
                ],
                'items' => $items,
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // BE #27: Platform Orders & Manual Payment Approval
    // -------------------------------------------------------------------------

    private function findOrderByIdentifier(string $identifier, bool $lock = false): ?object
    {
        $query = SubscriptionPayment::query();
        if (ctype_digit($identifier)) {
            $query->where('id', (int) $identifier);
        } elseif (Str::isUuid($identifier)) {
            $query->where('uuid', $identifier);
        } else {
            return null;
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * GET /api/v1/super-admin/platform/orders
     */
    public function listOrders(Request $request): JsonResponse
    {
        $query = DB::table('subscription_payments as sp')
            ->join('tenant_subscriptions as ts', 'sp.tenant_subscription_id', '=', 'ts.id')
            ->join('tenants as t', 'ts.tenant_id', '=', 't.id')
            ->leftJoin('payment_provider_accounts as ppa', 'sp.provider_account_id', '=', 'ppa.id')
            ->select([
                'sp.id',
                'sp.uuid',
                'sp.tenant_subscription_id',
                'sp.provider_account_id',
                'sp.merchant_reference',
                'sp.tran_id',
                'sp.bank_ref',
                'sp.expected_amount',
                'sp.expected_currency',
                'sp.paid_amount',
                'sp.paid_currency',
                'sp.status',
                'sp.paid_at',
                'sp.verified_at',
                'sp.applied_at',
                'sp.expires_at',
                'sp.created_at',
                'sp.updated_at',
                't.id as tenant_id',
                't.name as tenant_name',
                't.slug as tenant_slug',
                'ts.plan_id',
                'ts.plan_name',
                'ts.billing_cycle',
                'ts.status as subscription_status',
                'ppa.name as provider_name',
                'ppa.provider as provider_type',
            ]);

        if (Schema::hasColumn('subscription_payments', 'notes')) {
            $query->addSelect('sp.notes');
        }

        if ($request->filled('status')) {
            $query->where('sp.status', strtolower(trim((string) $request->query('status'))));
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $query->where(function ($sub) use ($term) {
                $sub->where('sp.merchant_reference', 'like', $term)
                    ->orWhere('t.name', 'like', $term)
                    ->orWhere('ts.plan_name', 'like', $term);
            });
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 25)));
        $orders = $query->orderByDesc('sp.id')->limit($perPage)->get()->map(function ($row) {
            $row->amount = (float) ($row->paid_amount ?? $row->expected_amount ?? 0);
            $row->currency = (string) ($row->paid_currency ?? $row->expected_currency ?? 'USD');
            $row->payment_method = $row->provider_type ?? $row->provider_name ?? null;
            $row->provider_reference = $row->bank_ref ?? $row->tran_id ?? $row->merchant_reference ?? null;
            $row->receipt_url = $row->receipt_url ?? null;
            $row->notes = $row->notes ?? null;

            return $row;
        });

        return response()->json([
            'success' => true,
            'data' => $orders,
        ]);
    }

    /**
     * POST /api/v1/super-admin/platform/orders/{id}/approve
     */
    public function approveOrder(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();

        $result = DB::transaction(function () use ($id, $actor) {
            $payment = $this->findOrderByIdentifier($id, lock: true);
            if (! $payment) {
                return ['error' => 'Order not found.', 'status' => 404];
            }

            $currentStatus = strtolower((string) $payment->status);
            if (! in_array($currentStatus, self::REVIEWABLE_PAYMENT_STATUSES, true)) {
                return [
                    'error' => "Order in status '{$currentStatus}' cannot be approved.",
                    'status' => 422,
                ];
            }

            $sub = app(PlatformSubscriptionPaymentService::class)
                ->reviewOrder($payment, true, null, $actor->id);

            return [
                'status' => 200,
                'tenant_id' => $sub ? (int) $sub->tenant_id : null,
                'payment' => DB::table('subscription_payments')->where('id', (int) $payment->id)->first(),
                'subscription' => $sub ? DB::table('tenant_subscriptions')->where('id', (int) $sub->id)->first() : null,
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['success' => false, 'message' => $result['error']], $result['status']);
        }

        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.order_approved',
            'billing',
            $request->ip(),
            [
                'order_id' => $result['payment']->id,
                'merchant_reference' => $result['payment']->merchant_reference,
                'tenant_id' => $result['tenant_id'],
            ],
            $result['tenant_id']
        );

        return response()->json([
            'success' => true,
            'message' => 'Order approved and subscription activated.',
            'data' => [
                'payment' => $result['payment'],
                'subscription' => $result['subscription'],
            ],
        ]);
    }

    /**
     * POST /api/v1/super-admin/platform/orders/{id}/reject
     */
    public function rejectOrder(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $actor = $request->user();

        $result = DB::transaction(function () use ($id, $validated, $actor) {
            $payment = $this->findOrderByIdentifier($id, lock: true);
            if (! $payment) {
                return ['error' => 'Order not found.', 'status' => 404];
            }

            $currentStatus = strtolower((string) $payment->status);
            if (! in_array($currentStatus, self::REVIEWABLE_PAYMENT_STATUSES, true)) {
                return [
                    'error' => "Order in status '{$currentStatus}' cannot be rejected.",
                    'status' => 422,
                ];
            }

            $sub = app(PlatformSubscriptionPaymentService::class)
                ->reviewOrder($payment, false, $validated['reason'], $actor->id);

            return [
                'status' => 200,
                'tenant_id' => $sub ? (int) $sub->tenant_id : null,
                'payment' => DB::table('subscription_payments')->where('id', (int) $payment->id)->first(),
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['success' => false, 'message' => $result['error']], $result['status']);
        }

        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.order_rejected',
            'billing',
            $request->ip(),
            [
                'order_id' => $result['payment']->id,
                'merchant_reference' => $result['payment']->merchant_reference,
                'reason' => $validated['reason'],
                'tenant_id' => $result['tenant_id'],
            ],
            $result['tenant_id']
        );

        return response()->json([
            'success' => true,
            'message' => 'Order rejected.',
            'data' => $result['payment'],
        ]);
    }

    /**
     * GET /api/v1/super-admin/platform/orders/{id}/invoice
     */
    public function orderInvoice(string $id): Response|JsonResponse
    {
        $query = DB::table('subscription_payments as sp')
            ->join('tenant_subscriptions as ts', 'sp.tenant_subscription_id', '=', 'ts.id')
            ->join('tenants as t', 'ts.tenant_id', '=', 't.id')
            ->leftJoin('payment_provider_accounts as ppa', 'sp.provider_account_id', '=', 'ppa.id')
            ->select([
                'sp.*',
                't.name as tenant_name',
                't.legal_name as tenant_legal_name',
                't.email as tenant_email',
                't.address as tenant_address',
                'ts.plan_name',
                'ts.billing_cycle',
                'ppa.name as provider_name',
            ]);

        if (ctype_digit($id)) {
            $query->where('sp.id', (int) $id);
        } elseif (Str::isUuid($id)) {
            $query->where('sp.uuid', $id);
        } else {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }

        $order = $query->first();
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }

        $invoiceNo = e('INV-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT));
        $merchantRef = e((string) $order->merchant_reference);
        $tenantName = e((string) ($order->tenant_legal_name ?: $order->tenant_name));
        $tenantEmail = e((string) ($order->tenant_email ?? ''));
        $tenantAddress = e((string) ($order->tenant_address ?? ''));
        $planName = e((string) ($order->plan_name ?? 'Platform Subscription'));
        $cycle = e(ucfirst((string) ($order->billing_cycle ?? 'monthly')));
        $providerName = e((string) ($order->provider_name ?? 'Platform Billing'));
        $status = e(strtoupper((string) $order->status));
        $currency = e((string) ($order->paid_currency ?: $order->expected_currency ?: 'USD'));
        $amount = e(number_format((float) ($order->paid_amount ?? $order->expected_amount ?? 0), 2));
        $issuedDate = e($order->created_at ? Carbon::parse($order->created_at)->format('Y-m-d') : now()->format('Y-m-d'));
        $paidDate = e($order->paid_at ? Carbon::parse($order->paid_at)->format('Y-m-d H:i') : 'Unpaid');
        $notes = e((string) ($order->notes ?? ''));

        $notesBlock = $notes !== '' ? "<p><strong>Notes:</strong> {$notes}</p>" : '';

        $rowsHtml = '';
        if (Schema::hasTable('subscription_payment_items')) {
            $paymentItems = DB::table('subscription_payment_items')
                ->where('subscription_payment_id', $order->id)
                ->orderBy('id')
                ->get();
            foreach ($paymentItems as $pi) {
                $desc = e((string) $pi->description);
                $itemAmt = e(number_format((float) $pi->total_amount, 2));
                $rowsHtml .= "<tr><td>{$desc}</td><td>{$cycle}</td><td>{$providerName}</td><td>{$itemAmt}</td></tr>";
            }
        }
        if ($rowsHtml === '') {
            $rowsHtml = "<tr><td>{$planName}</td><td>{$cycle}</td><td>{$providerName}</td><td>{$amount}</td></tr>";
        }

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Tax Invoice {$invoiceNo}</title>
<style>
  body { font-family: Arial, sans-serif; color: #111827; margin: 32px; }
  .header { display: flex; justify-content: space-between; border-bottom: 2px solid #e5e7eb; padding-bottom: 16px; }
  table { width: 100%; border-collapse: collapse; margin-top: 24px; }
  th, td { border: 1px solid #d1d5db; padding: 10px; text-align: left; }
  th { background: #f3f4f6; }
  .total { text-align: right; font-size: 18px; font-weight: bold; margin-top: 16px; }
</style>
</head>
<body>
  <div class="header">
    <div>
      <h1>CodeBridges Tax Invoice</h1>
      <p>Invoice #: <strong>{$invoiceNo}</strong><br>Reference: {$merchantRef}</p>
    </div>
    <div>
      <p>Status: <strong>{$status}</strong><br>Issued: {$issuedDate}<br>Paid: {$paidDate}</p>
    </div>
  </div>
  <div>
    <h3>Bill To</h3>
    <p>{$tenantName}<br>{$tenantEmail}<br>{$tenantAddress}</p>
  </div>
  <table>
    <thead>
      <tr>
        <th>Description</th>
        <th>Billing Cycle</th>
        <th>Provider</th>
        <th>Amount ({$currency})</th>
      </tr>
    </thead>
    <tbody>
      {$rowsHtml}
    </tbody>
  </table>
  <p class="total">Total: {$currency} {$amount}</p>
  {$notesBlock}
</body>
</html>
HTML;

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // -------------------------------------------------------------------------
    // BE #28: Platform Feature Flags CRUD
    // -------------------------------------------------------------------------

    private function formatFeatureFlag(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'key' => (string) $row->key,
            'name' => (string) $row->name,
            'description' => $row->description,
            'is_enabled' => (bool) $row->is_enabled,
            'rollout_pct' => (int) $row->rollout_pct,
            'target_tiers' => $row->target_tiers ? json_decode((string) $row->target_tiers, true) : [],
            'target_tenant_ids' => $row->target_tenant_ids ? json_decode((string) $row->target_tenant_ids, true) : [],
            'created_by' => $row->created_by ? (int) $row->created_by : null,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    /**
     * GET /api/v1/super-admin/feature-flags
     */
    public function listFeatureFlags(): JsonResponse
    {
        $flags = DB::table('platform_feature_flags')
            ->orderBy('key')
            ->get()
            ->map(fn (object $row) => $this->formatFeatureFlag($row))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $flags,
        ]);
    }

    /**
     * POST /api/v1/super-admin/feature-flags
     */
    public function storeFeatureFlag(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9._-]+$/', 'unique:platform_feature_flags,key'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_enabled' => ['sometimes', 'boolean'],
            'rollout_pct' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'target_tiers' => ['nullable', 'array'],
            'target_tiers.*' => ['string', 'max:50'],
            'target_tenant_ids' => ['nullable', 'array'],
            'target_tenant_ids.*' => ['integer', 'min:1'],
        ]);

        $actor = $request->user();
        $id = DB::table('platform_feature_flags')->insertGetId([
            'key' => $validated['key'],
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_enabled' => (bool) ($validated['is_enabled'] ?? false),
            'rollout_pct' => (int) ($validated['rollout_pct'] ?? 0),
            'target_tiers' => isset($validated['target_tiers']) ? json_encode(array_values($validated['target_tiers'])) : null,
            'target_tenant_ids' => isset($validated['target_tenant_ids']) ? json_encode(array_values(array_map('intval', $validated['target_tenant_ids']))) : null,
            'created_by' => $actor?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $flag = $this->formatFeatureFlag(DB::table('platform_feature_flags')->where('id', $id)->first());

        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.feature_flag_created',
            'system',
            $request->ip(),
            ['flag_id' => $id, 'key' => $flag['key'], 'is_enabled' => $flag['is_enabled']],
            platform: true
        );

        return response()->json([
            'success' => true,
            'message' => 'Feature flag created.',
            'data' => $flag,
        ], 201);
    }

    /**
     * PUT /api/v1/super-admin/feature-flags/{id}
     */
    public function updateFeatureFlag(Request $request, int $id): JsonResponse
    {
        $existing = DB::table('platform_feature_flags')->where('id', $id)->first();
        if (! $existing) {
            return response()->json(['success' => false, 'message' => 'Feature flag not found.'], 404);
        }

        $validated = $request->validate([
            'key' => ['sometimes', 'required', 'string', 'max:80', 'regex:/^[a-z0-9._-]+$/', Rule::unique('platform_feature_flags', 'key')->ignore($id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_enabled' => ['sometimes', 'boolean'],
            'rollout_pct' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'target_tiers' => ['nullable', 'array'],
            'target_tiers.*' => ['string', 'max:50'],
            'target_tenant_ids' => ['nullable', 'array'],
            'target_tenant_ids.*' => ['integer', 'min:1'],
        ]);

        $updates = ['updated_at' => now()];
        foreach (['key', 'name', 'description', 'is_enabled', 'rollout_pct'] as $col) {
            if (array_key_exists($col, $validated)) {
                $updates[$col] = $validated[$col];
            }
        }
        if (array_key_exists('target_tiers', $validated)) {
            $updates['target_tiers'] = $validated['target_tiers'] !== null ? json_encode(array_values($validated['target_tiers'])) : null;
        }
        if (array_key_exists('target_tenant_ids', $validated)) {
            $updates['target_tenant_ids'] = $validated['target_tenant_ids'] !== null ? json_encode(array_values(array_map('intval', $validated['target_tenant_ids']))) : null;
        }

        DB::table('platform_feature_flags')->where('id', $id)->update($updates);
        $flag = $this->formatFeatureFlag(DB::table('platform_feature_flags')->where('id', $id)->first());

        $actor = $request->user();
        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.feature_flag_updated',
            'system',
            $request->ip(),
            ['flag_id' => $id, 'key' => $flag['key'], 'is_enabled' => $flag['is_enabled'], 'rollout_pct' => $flag['rollout_pct']],
            platform: true
        );

        return response()->json([
            'success' => true,
            'message' => 'Feature flag updated.',
            'data' => $flag,
        ]);
    }

    /**
     * DELETE /api/v1/super-admin/feature-flags/{id}
     */
    public function destroyFeatureFlag(Request $request, int $id): JsonResponse
    {
        $existing = DB::table('platform_feature_flags')->where('id', $id)->first();
        if (! $existing) {
            return response()->json(['success' => false, 'message' => 'Feature flag not found.'], 404);
        }

        DB::table('platform_feature_flags')->where('id', $id)->delete();

        $actor = $request->user();
        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.feature_flag_deleted',
            'system',
            $request->ip(),
            ['flag_id' => $id, 'key' => $existing->key],
            platform: true
        );

        return response()->json([
            'success' => true,
            'message' => 'Feature flag deleted.',
        ]);
    }

    // -------------------------------------------------------------------------
    // BE #20: Cross-Tenant Platform Backups
    // -------------------------------------------------------------------------

    /**
     * GET /api/v1/super-admin/infrastructure/backups
     */
    public function listBackups(): JsonResponse
    {
        $runs = DB::table('platform_backup_runs')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $runs,
        ]);
    }

    /**
     * POST /api/v1/super-admin/infrastructure/backups
     */
    public function triggerBackup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'service' => ['sometimes', 'string', 'max:40', 'regex:/^[a-zA-Z0-9._-]+$/'],
            'backup_type' => ['sometimes', 'in:manual,scheduled'],
        ]);

        $actor = $request->user();
        $run = RunAllTenantsBackupCommand::executeBackup(
            backupType: $validated['backup_type'] ?? 'manual',
            service: $validated['service'] ?? 'auth-service',
            triggeredBy: $actor?->id
        );

        AuditLogController::log(
            $actor?->id,
            (string) ($actor?->name ?? $actor?->email ?? 'super_admin'),
            'super_admin.backup_triggered',
            'infrastructure',
            $request->ip(),
            [
                'backup_uuid' => $run->uuid,
                'status' => $run->status,
                'service' => $run->service,
                'size_bytes' => $run->size_bytes,
            ],
            platform: true
        );

        $httpStatus = $run->status === 'completed' ? 201 : 500;

        return response()->json([
            'success' => $run->status === 'completed',
            'message' => $run->status === 'completed' ? 'Encrypted platform backup completed.' : 'Platform backup failed.',
            'data' => $run,
        ], $httpStatus);
    }

    /**
     * GET /api/v1/super-admin/infrastructure/backups/{id}/download
     */
    public function downloadBackup(string $id): StreamedResponse|JsonResponse
    {
        $run = ctype_digit($id)
            ? DB::table('platform_backup_runs')->where('id', (int) $id)->first()
            : (Str::isUuid($id) ? DB::table('platform_backup_runs')->where('uuid', $id)->first() : null);

        if (! $run) {
            return response()->json(['success' => false, 'message' => 'Backup run not found.'], 404);
        }

        if ($run->status !== 'completed') {
            return response()->json(['success' => false, 'message' => 'Backup is not complete.'], 409);
        }
        $filePath = (string) ($run->file_path ?? '');
        $normalized = str_replace('\\', '/', $filePath);
        if (
            $normalized === ''
            || ! str_starts_with($normalized, 'platform-backups/')
            || str_contains($normalized, '..')
            || basename($normalized) === ''
        ) {
            return response()->json(['success' => false, 'message' => 'Invalid backup archive path.'], 400);
        }

        if (! Storage::disk('local')->exists($normalized)) {
            return response()->json(['success' => false, 'message' => 'Backup archive file is unavailable.'], 404);
        }

        $stream = Storage::disk('local')->readStream($normalized);
        abort_unless(is_resource($stream), 404);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        if (! hash_equals((string) $run->sha256, hash_final($hash)) || ! rewind($stream)) {
            fclose($stream);

            return response()->json(['success' => false, 'message' => 'Backup integrity check failed.'], 409);
        }
        abort_unless($this->recordAuditLog('super_admin.backup_downloaded', 'infrastructure', 'backup', (string) $run->id, platform: true), 500);

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, basename($normalized), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Backup-Sha256' => $run->sha256,
        ]);
    }

    private function normalizeEndpointPath(?string $rawPath): string
    {
        $clean = trim((string) strtok((string) $rawPath, '?'));
        $clean = '/'.ltrim($clean, '/');

        // Collapse UUIDs and numeric IDs in legacy raw paths into normalized route placeholders
        $clean = (string) preg_replace(
            '#/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?=/|$)#i',
            '/{uuid}',
            $clean
        );
        $clean = (string) preg_replace('#/(\d+)(?=/|$)#', '/{id}', $clean);

        return $clean === '' ? '/' : $clean;
    }

    private function aggregateByRoute($query): array
    {
        $rows = (clone $query)
            ->select(['method', 'path', 'service_name', 'duration_ms'])
            ->get();

        $groups = [];
        foreach ($rows as $row) {
            if ($row->duration_ms === null || ! is_numeric($row->duration_ms)) {
                continue;
            }
            $duration = (float) $row->duration_ms;
            if ($duration <= 0) {
                continue;
            }

            $method = strtoupper((string) ($row->method ?: 'GET'));
            $normalizedPath = $this->normalizeEndpointPath($row->path);
            $serviceName = (string) ($row->service_name ?: 'auth-service');
            $groupKey = "{$serviceName}|{$method}|{$normalizedPath}";

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'method' => $method,
                    'path' => $normalizedPath,
                    'service_name' => $serviceName,
                    'durations' => [],
                ];
            }

            $groups[$groupKey]['durations'][] = $duration;
        }

        $aggregated = [];
        foreach ($groups as $group) {
            $durations = $group['durations'];
            sort($durations, SORT_NUMERIC);
            $count = count($durations);
            $avgMs = round(array_sum($durations) / $count, 1);
            $maxMs = (int) round(max($durations));
            $p95Index = max(0, (int) ceil(0.95 * $count) - 1);
            $p95Ms = round($durations[$p95Index], 1);

            $aggregated[] = [
                'route' => $group['method'].' '.$group['path'],
                'method' => $group['method'],
                'path' => $group['path'],
                'service_name' => $group['service_name'],
                'request_count' => $count,
                'count' => $count,
                'avg_ms' => $avgMs,
                'avg_duration_ms' => $avgMs,
                'p95_ms' => $p95Ms,
                'max_ms' => $maxMs,
                'max_duration_ms' => $maxMs,
            ];
        }

        usort($aggregated, static function (array $a, array $b): int {
            return ($b['avg_ms'] <=> $a['avg_ms'])
                ?: ($b['max_ms'] <=> $a['max_ms'])
                ?: ($b['request_count'] <=> $a['request_count']);
        });

        return $aggregated;
    }

    /**
     * GET /api/v1/super-admin/infrastructure/slow-queries
     */
    public function slowQueries(Request $request): JsonResponse
    {
        $request->validate([
            'threshold_ms' => ['nullable', 'integer', 'min:1', 'max:60000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
            'service' => ['nullable', 'string', 'max:120'],
            'service_name' => ['nullable', 'string', 'max:120'],
            'path' => ['nullable', 'string', 'max:200'],
            'from_date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'include_docs' => ['nullable', 'boolean'],
        ]);

        $thresholdMs = max(1, min(60000, (int) $request->query('threshold_ms', 500)));
        $limit = max(1, min(200, (int) $request->query('limit', 50)));

        $query = DB::table('api_request_logs')
            ->whereNotNull('duration_ms')
            ->where('duration_ms', '>', 0)
            ->where('duration_ms', '>=', $thresholdMs);

        $fromDate = $request->query('from_date') ?: $request->query('from');
        $toDate = $request->query('to_date') ?: $request->query('to');

        if ($fromDate) {
            $query->where('created_at', '>=', Carbon::parse((string) $fromDate)->startOfDay());
        }
        if ($toDate) {
            $query->where('created_at', '<=', Carbon::parse((string) $toDate)->endOfDay());
        }
        if (! $fromDate && ! $toDate) {
            $query->where('created_at', '>=', now()->subDays(7));
        }

        // Exclude Scramble documentation routes from API slowest-endpoint metrics by default
        if (! $request->boolean('include_docs')) {
            $query->where(function ($q): void {
                $q->whereNull('route_name')
                    ->orWhere('route_name', 'not like', 'scramble.%');
            })->where('path', 'not like', 'docs/api%')
                ->where('path', 'not like', '/docs/api%');
        }

        if ($request->filled('tenant_id')) {
            $query->where('tenant_id', (int) $request->query('tenant_id'));
        }

        $serviceFilter = $request->query('service') ?: $request->query('service_name');
        if (is_string($serviceFilter) && trim($serviceFilter) !== '') {
            $query->where('service_name', trim($serviceFilter));
        }

        if ($request->filled('path')) {
            $query->whereRaw("LOWER(path) LIKE ? ESCAPE '!'", [SchemaGuard::containsLikePattern((string) $request->query('path'))]);
        }

        $items = (clone $query)
            ->select([
                'id',
                'uuid',
                'request_id',
                'tenant_id',
                'user_id',
                'service_name',
                'method',
                'path',
                'route_name',
                'status_code',
                'duration_ms',
                'error_code',
                'created_at',
            ])
            ->orderByDesc('duration_ms')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $row->path = $this->normalizeEndpointPath($row->path);
                $row->duration_ms = (int) $row->duration_ms;

                return $row;
            });

        $byRoute = $this->aggregateByRoute($query);
        $services = collect($byRoute)->pluck('service_name')->filter()->unique()->sort()->values()->all();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'by_route' => $byRoute,
                'services' => $services,
                'threshold_ms' => $thresholdMs,
            ],
        ]);
    }

    /**
     * GET /api/v1/super-admin/infrastructure/error-logs
     */
    public function errorLogs(Request $request): JsonResponse
    {
        $minStatus = max(400, min(599, (int) $request->query('min_status', 400)));
        $limit = max(1, min(200, (int) $request->query('limit', 50)));

        $query = DB::table('api_request_logs')->where('created_at', '>=', now()->subDays(7))
            ->where('status_code', '>=', $minStatus)
            ->select([
                'id',
                'uuid',
                'request_id',
                'tenant_id',
                'user_id',
                'service_name',
                'method',
                'path',
                'route_name',
                'status_code',
                'duration_ms',
                'error_code',
                DB::raw('NULL as error_message'),
                'created_at',
            ]);

        if ($request->filled('tenant_id')) {
            $query->where('tenant_id', (int) $request->query('tenant_id'));
        }
        if ($request->filled('status_code')) {
            $query->where('status_code', (int) $request->query('status_code'));
        }
        if ($request->filled('path')) {
            $query->whereRaw("LOWER(path) LIKE ? ESCAPE '!'", [SchemaGuard::containsLikePattern((string) $request->query('path'))]);
        }

        $items = (clone $query)->orderByDesc('id')->limit($limit)->get();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'by_route' => $this->aggregateByRoute($query),
                'threshold_ms' => null,
            ],
        ]);
    }
}
