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
use App\Models\Billing\PaymentProviderAccount;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
            'has_webhook_secret' => filled($account->rsa_private_key_encrypted),
            'webhook_secret_masked' => filled($account->rsa_private_key_encrypted) ? '••••••••' : null,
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

        $account = PaymentProviderAccount::create([
            'uuid' => (string) Str::uuid(),
            'name' => $validated['name'],
            'provider' => strtolower($validated['provider']),
            'merchant_id' => $validated['merchant_id'],
            'environment' => $validated['environment'] ?? 'sandbox',
            'api_base_url' => $validated['api_base_url'],
            'api_key_encrypted' => Crypt::encryptString($validated['api_key']),
            'rsa_public_key' => $validated['rsa_public_key'] ?? null,
            'rsa_private_key_encrypted' => ! empty($validated['webhook_secret'])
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
            ]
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
    public function updateGateway(Request $request, ?string $id = null): JsonResponse
    {
        $identifier = $id ?? (string) ($request->input('id') ?? $request->input('uuid') ?? '');
        $account = null;

        if ($identifier !== '') {
            $account = ctype_digit($identifier)
                ? PaymentProviderAccount::find((int) $identifier)
                : PaymentProviderAccount::where('uuid', $identifier)->first();
        } elseif ($request->filled('provider')) {
            $account = PaymentProviderAccount::where('provider', strtolower((string) $request->input('provider')))
                ->orderByDesc('id')
                ->first();
        }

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
            $updates['rsa_private_key_encrypted'] = Crypt::encryptString($validated['webhook_secret']);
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
            ]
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

        $activeSubs = DB::table('tenant_subscriptions')
            ->where('status', 'active')
            ->select(['id', 'agreed_price', 'price', 'billing_cycle', 'currency'])
            ->get();

        $mrr = 0.0;
        foreach ($activeSubs as $sub) {
            $baseAmount = (float) ($sub->agreed_price !== null ? $sub->agreed_price : ($sub->price ?? 0));
            $cycle = strtolower((string) ($sub->billing_cycle ?? 'monthly'));
            $monthly = match ($cycle) {
                'yearly', 'annual' => $baseAmount / 12.0,
                'quarterly' => $baseAmount / 3.0,
                'weekly' => $baseAmount * 4.3333,
                default => $baseAmount,
            };
            $mrr += $monthly;
        }

        $mrr = round($mrr, 2);
        $activeSubscribers = $activeSubs->count();
        $arr = round($mrr * 12.0, 2);
        $arpu = $activeSubscribers > 0 ? round($mrr / $activeSubscribers, 2) : 0.0;

        $trialSubscribers = DB::table('tenant_subscriptions')
            ->where('status', 'trial')
            ->count();

        $churnedSubscribers = DB::table('tenant_subscriptions')
            ->whereIn('status', ['cancelled', 'expired'])
            ->where(function ($query) use ($cutoff) {
                $query->where('cancelled_at', '>=', $cutoff)
                    ->orWhere(function ($inner) use ($cutoff) {
                        $inner->whereNull('cancelled_at')
                            ->where('updated_at', '>=', $cutoff);
                    });
            })
            ->count();

        $denominator = $activeSubscribers + $churnedSubscribers;
        $churnRatePct = $denominator > 0 ? round(($churnedSubscribers / $denominator) * 100.0, 2) : 0.0;

        $paidRows = DB::table('subscription_payments')
            ->whereIn('status', ['paid', 'completed'])
            ->where('paid_at', '>=', $cutoff)
            ->select(['paid_amount', 'expected_amount'])
            ->get();

        $totalCollected30d = 0.0;
        foreach ($paidRows as $row) {
            $totalCollected30d += (float) ($row->paid_amount !== null ? $row->paid_amount : ($row->expected_amount ?? 0));
        }
        $totalCollected30d = round($totalCollected30d, 2);

        $pendingOrdersAmount = round((float) DB::table('subscription_payments')
            ->whereIn('status', self::REVIEWABLE_PAYMENT_STATUSES)
            ->sum('expected_amount'), 2);

        return response()->json([
            'success' => true,
            'data' => [
                'mrr' => $mrr,
                'arr' => $arr,
                'arpu' => $arpu,
                'active_subscribers' => $activeSubscribers,
                'trial_subscribers' => $trialSubscribers,
                'churned_subscribers' => $churnedSubscribers,
                'churn_rate_pct' => $churnRatePct,
                'total_collected_30d' => $totalCollected30d,
                'pending_orders_amount' => $pendingOrdersAmount,
                'currency' => 'USD',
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
            ? DB::table('tenant_subscriptions')
                ->select(['id', 'tenant_id', 'plan_name', 'status', 'expires_at', 'billing_cycle'])
                ->orderByDesc('id')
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
            if (! $lastLoginRaw && Schema::hasTable('personal_access_tokens') && Schema::hasTable('tenant_users')) {
                $lastLoginRaw = DB::table('personal_access_tokens as pat')
                    ->join('tenant_users as tu', 'pat.tokenable_id', '=', 'tu.user_id')
                    ->where('tu.tenant_id', $tid)
                    ->whereIn('pat.tokenable_type', ['App\\Models\\Auth\\User', 'App\\Models\\User', 'user'])
                    ->max('pat.last_used_at');
            }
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
        $query = DB::table('subscription_payments');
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

            $now = now();
            DB::table('subscription_payments')
                ->where('id', (int) $payment->id)
                ->update([
                    'status' => 'paid',
                    'paid_amount' => $payment->paid_amount ?? $payment->expected_amount,
                    'paid_currency' => $payment->paid_currency ?? $payment->expected_currency,
                    'paid_at' => $now,
                    'verified_at' => $now,
                    'applied_at' => $now,
                    'updated_at' => $now,
                ]);

            $sub = DB::table('tenant_subscriptions')
                ->where('id', (int) $payment->tenant_subscription_id)
                ->lockForUpdate()
                ->first();

            if ($sub) {
                $existingExp = $sub->expires_at ? Carbon::parse($sub->expires_at) : null;
                $cycle = strtolower((string) ($sub->billing_cycle ?? 'monthly'));
                if (! $existingExp || $existingExp->isPast()) {
                    $newExp = match ($cycle) {
                        'yearly', 'annual' => $now->copy()->addYear(),
                        'quarterly' => $now->copy()->addMonths(3),
                        'weekly' => $now->copy()->addWeek(),
                        default => $now->copy()->addMonth(),
                    };
                } else {
                    $newExp = $existingExp;
                }

                DB::table('tenant_subscriptions')
                    ->where('id', (int) $sub->id)
                    ->update([
                        'status' => 'active',
                        'starts_at' => $sub->starts_at ?? $now,
                        'expires_at' => $newExp,
                        'updated_at' => $now,
                    ]);

                if (
                    ! empty($sub->plan_id)
                    && Schema::hasTable('subscription_plan_modules')
                    && Schema::hasTable('tenant_modules')
                ) {
                    $moduleIds = DB::table('subscription_plan_modules')
                        ->where('plan_id', (int) $sub->plan_id)
                        ->pluck('module_id');

                    foreach ($moduleIds as $moduleId) {
                        DB::table('tenant_modules')->updateOrInsert(
                            [
                                'tenant_id' => (int) $sub->tenant_id,
                                'module_id' => (string) $moduleId,
                            ],
                            [
                                'is_active' => true,
                                'activated_by' => $actor?->id,
                                'activated_at' => $now,
                                'updated_at' => $now,
                                'created_at' => $now,
                            ]
                        );
                    }
                }

                if (Schema::hasTable('subscription_billing_events')) {
                    DB::table('subscription_billing_events')->insert([
                        'tenant_subscription_id' => (int) $sub->id,
                        'subscription_payment_id' => Schema::hasColumn('subscription_billing_events', 'subscription_payment_id') ? (int) $payment->id : null,
                        'event_type' => 'manual_payment_approved',
                        'old_values' => json_encode(['payment_status' => $currentStatus, 'subscription_status' => $sub->status]),
                        'new_values' => json_encode(['payment_status' => 'paid', 'subscription_status' => 'active', 'expires_at' => $newExp->toIso8601String()]),
                        'triggered_by' => $actor?->id,
                        'created_at' => $now,
                    ]);
                }
            }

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

            $now = now();
            $updateData = [
                'status' => 'rejected',
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('subscription_payments', 'notes')) {
                $updateData['notes'] = $validated['reason'];
            }

            DB::table('subscription_payments')
                ->where('id', (int) $payment->id)
                ->update($updateData);

            $sub = DB::table('tenant_subscriptions')
                ->where('id', (int) $payment->tenant_subscription_id)
                ->first();

            if ($sub && Schema::hasTable('subscription_billing_events')) {
                DB::table('subscription_billing_events')->insert([
                    'tenant_subscription_id' => (int) $sub->id,
                    'subscription_payment_id' => Schema::hasColumn('subscription_billing_events', 'subscription_payment_id') ? (int) $payment->id : null,
                    'event_type' => 'manual_payment_rejected',
                    'old_values' => json_encode(['payment_status' => $currentStatus]),
                    'new_values' => json_encode(['payment_status' => 'rejected', 'reason' => $validated['reason']]),
                    'triggered_by' => $actor?->id,
                    'created_at' => $now,
                ]);
            }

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
      <tr>
        <td>{$planName}</td>
        <td>{$cycle}</td>
        <td>{$providerName}</td>
        <td>{$amount}</td>
      </tr>
    </tbody>
  </table>
  <p class="total">Total: {$currency} {$amount}</p>
  {$notesBlock}
</body>
</html>
HTML;

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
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
            ['flag_id' => $id, 'key' => $flag['key'], 'is_enabled' => $flag['is_enabled']]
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
            ['flag_id' => $id, 'key' => $flag['key'], 'is_enabled' => $flag['is_enabled'], 'rollout_pct' => $flag['rollout_pct']]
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
            ['flag_id' => $id, 'key' => $existing->key]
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
            ]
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
    public function downloadBackup(string $id): Response|JsonResponse
    {
        $run = ctype_digit($id)
            ? DB::table('platform_backup_runs')->where('id', (int) $id)->first()
            : (Str::isUuid($id) ? DB::table('platform_backup_runs')->where('uuid', $id)->first() : null);

        if (! $run) {
            return response()->json(['success' => false, 'message' => 'Backup run not found.'], 404);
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

        $contents = (string) Storage::disk('local')->get($normalized);
        $downloadName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($normalized)) ?: "backup_{$run->id}.json.enc";

        return response($contents, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => "attachment; filename=\"{$downloadName}\"",
            'X-Content-Type-Options' => 'nosniff',
            'X-Backup-Sha256' => (string) ($run->sha256 ?? ''),
        ]);
    }

    // -------------------------------------------------------------------------
    // BE #40: Slow Queries & API Error Logs Telemetry
    // -------------------------------------------------------------------------

    private function aggregateByRoute($items): array
    {
        $grouped = [];
        foreach ($items as $item) {
            $routeKey = strtoupper((string) $item->method).' '.((string) ($item->route_name ?: $item->path));
            if (! isset($grouped[$routeKey])) {
                $grouped[$routeKey] = [
                    'route' => $routeKey,
                    'method' => strtoupper((string) $item->method),
                    'path' => (string) ($item->route_name ?: $item->path),
                    'count' => 0,
                    'total_duration_ms' => 0,
                    'max_duration_ms' => 0,
                ];
            }
            $dur = (int) ($item->duration_ms ?? 0);
            $grouped[$routeKey]['count']++;
            $grouped[$routeKey]['total_duration_ms'] += $dur;
            if ($dur > $grouped[$routeKey]['max_duration_ms']) {
                $grouped[$routeKey]['max_duration_ms'] = $dur;
            }
        }

        $byRoute = [];
        foreach ($grouped as $row) {
            $byRoute[] = [
                'route' => $row['route'],
                'method' => $row['method'],
                'path' => $row['path'],
                'count' => $row['count'],
                'avg_duration_ms' => $row['count'] > 0 ? round($row['total_duration_ms'] / $row['count'], 1) : 0.0,
                'max_duration_ms' => $row['max_duration_ms'],
            ];
        }

        usort($byRoute, fn (array $a, array $b) => $b['max_duration_ms'] <=> $a['max_duration_ms']);

        return $byRoute;
    }

    /**
     * GET /api/v1/super-admin/infrastructure/slow-queries
     */
    public function slowQueries(Request $request): JsonResponse
    {
        $thresholdMs = max(50, min(60000, (int) $request->query('threshold_ms', 500)));
        $limit = max(1, min(200, (int) $request->query('limit', 50)));

        $query = DB::table('api_request_logs')
            ->where('duration_ms', '>=', $thresholdMs)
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
            ]);

        if ($request->filled('tenant_id')) {
            $query->where('tenant_id', (int) $request->query('tenant_id'));
        }
        if ($request->filled('path')) {
            $query->where('path', 'like', '%'.trim((string) $request->query('path')).'%');
        }

        $items = $query->orderByDesc('duration_ms')->orderByDesc('id')->limit($limit)->get();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'by_route' => $this->aggregateByRoute($items),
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

        $query = DB::table('api_request_logs')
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
                'error_message',
                'created_at',
            ]);

        if ($request->filled('tenant_id')) {
            $query->where('tenant_id', (int) $request->query('tenant_id'));
        }
        if ($request->filled('status_code')) {
            $query->where('status_code', (int) $request->query('status_code'));
        }
        if ($request->filled('path')) {
            $query->where('path', 'like', '%'.trim((string) $request->query('path')).'%');
        }

        $items = $query->orderByDesc('id')->limit($limit)->get();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'by_route' => $this->aggregateByRoute($items),
                'threshold_ms' => null,
            ],
        ]);
    }
}
