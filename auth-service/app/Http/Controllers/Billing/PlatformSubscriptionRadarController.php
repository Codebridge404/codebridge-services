<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Models\Billing\SubscriptionBillingEvent;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Organization\TenantSubscription;
use App\Services\UserAuthorizationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlatformSubscriptionRadarController extends Controller
{
    /**
     * Subscription Renewal Radar: expiring within 7/14/30 days + separate overdue/grace-period list.
     * GET /api/v1/super-admin/subscriptions/expiring?within_days=7|14|30
     */
    public function expiring(Request $request): JsonResponse
    {
        if (! UserAuthorizationService::hasPlatformPermission($request->user(), 'platform.radar.manage')) {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN',
                'message' => 'Platform subscription radar authorization required.',
            ], 403);
        }

        if ($request->has('include_overdue')) {
            $request->merge(['include_overdue' => filter_var($request->input('include_overdue'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $request->input('include_overdue')]);
        }

        $validated = $request->validate([
            'within_days' => ['nullable', 'integer', 'in:7,14,30'],
            'include_overdue' => ['nullable', 'boolean'],
        ]);

        $withinDays = (int) ($validated['within_days'] ?? 30);
        $includeOverdue = (bool) ($validated['include_overdue'] ?? true);
        $now = Carbon::now();
        $cutoff = $now->copy()->addDays($withinDays);

        $expiringRows = $this->fetchRadarSubscriptions($now, $cutoff);
        $overdueRows = $includeOverdue ? $this->fetchRadarSubscriptions($now, null) : collect();

        $allSubIds = $expiringRows->pluck('id')->merge($overdueRows->pluck('id'))->unique()->values()->all();
        $latestPayments = empty($allSubIds)
            ? collect()
            : SubscriptionPayment::query()
                ->whereIn('id', SubscriptionPayment::query()->whereIn('tenant_subscription_id', $allSubIds)
                    ->selectRaw('MAX(id)')->groupBy('tenant_subscription_id'))
                ->get(['id', 'tenant_subscription_id', 'status'])
                ->keyBy('tenant_subscription_id');

        $formatRow = function ($row) use ($now, $latestPayments): array {
            $expiresAt = Carbon::parse($row->expires_at);
            $latestPayment = $latestPayments->get($row->id);
            $paymentStatus = $latestPayment ? (string) $latestPayment->status : 'unpaid';

            return [
                'subscription_id' => (string) ($row->uuid ?? $row->id),
                'numeric_subscription_id' => (int) $row->id,
                'tenant_id' => (string) ($row->tenant_uuid ?? $row->tenant_id),
                'numeric_tenant_id' => (int) $row->tenant_id,
                'tenant_name' => (string) $row->tenant_name,
                'plan' => (string) ($row->plan_name ?? ''),
                'status' => (string) $row->status,
                'expires_at' => $expiresAt->toIso8601String(),
                'days_remaining' => (int) $now->diffInDays($expiresAt, false),
                'payment_status' => $paymentStatus,
                'grace_period_ends_at' => $row->grace_period_ends_at
                    ? Carbon::parse($row->grace_period_ends_at)->toIso8601String()
                    : null,
                'last_reminder_sent_at' => $row->last_reminder_sent_at
                    ? Carbon::parse($row->last_reminder_sent_at)->toIso8601String()
                    : null,
                'last_reminder_type' => $row->last_reminder_type,
            ];
        };

        $expiringData = $expiringRows->map($formatRow)->values()->all();
        $overdueData = $overdueRows->map($formatRow)->values()->all();

        return response()->json([
            'success' => true,
            'data' => $expiringData,
            'overdue' => $overdueData,
            'meta' => [
                'within_days' => $withinDays,
                'expiring_count' => count($expiringData),
                'overdue_count' => count($overdueData),
            ],
        ]);
    }

    /**
     * Extend a tenant subscription's grace period with mandatory audit reason.
     * Does NOT mark unpaid payments as paid.
     * POST /api/v1/super-admin/subscriptions/{id}/extend-grace-period
     */
    public function extendGracePeriod(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformPermission($actor, 'platform.radar.manage')) {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN',
                'message' => 'Platform subscription radar authorization required.',
            ], 403);
        }

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:60', 'required_without:grace_period_ends_at'],
            'grace_period_ends_at' => ['nullable', 'date', 'after:now', 'required_without:days'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $subscription = is_numeric($id)
            ? TenantSubscription::where('id', (int) $id)->first()
            : TenantSubscription::where('uuid', $id)->first();

        if (! $subscription) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant subscription not found.',
            ], 404);
        }

        $oldGraceEnd = $subscription->grace_period_ends_at?->toIso8601String();
        $oldStatus = (string) $subscription->status;

        $baseDate = $subscription->grace_period_ends_at && $subscription->grace_period_ends_at->isFuture()
            ? $subscription->grace_period_ends_at->copy()
            : ($subscription->expires_at && $subscription->expires_at->isFuture()
                ? $subscription->expires_at->copy()
                : now());

        $newGraceEnd = ! empty($validated['grace_period_ends_at'])
            ? Carbon::parse($validated['grace_period_ends_at'])
            : $baseDate->addDays((int) $validated['days']);

        if ($newGraceEnd->gt(now()->addDays(60))) {
            throw ValidationException::withMessages(['grace_period_ends_at' => 'Grace periods cannot extend more than 60 days from today.']);
        }

        DB::transaction(function () use ($subscription, $newGraceEnd, $oldGraceEnd, $oldStatus, $validated, $actor) {
            $subscription->grace_period_ends_at = $newGraceEnd;
            if ($oldStatus === 'expired') {
                $subscription->status = 'past_due';
            }
            $subscription->save();

            SubscriptionBillingEvent::create([
                'tenant_subscription_id' => $subscription->id,
                'subscription_payment_id' => null,
                'event_type' => 'grace_period_extended',
                'amount' => null,
                'currency' => $subscription->currency ?? 'USD',
                'old_values' => [
                    'status' => $oldStatus,
                    'grace_period_ends_at' => $oldGraceEnd,
                ],
                'new_values' => [
                    'status' => $subscription->status,
                    'grace_period_ends_at' => $newGraceEnd->toIso8601String(),
                    'reason' => $validated['reason'],
                ],
                'triggered_by' => $actor?->id,
                'created_at' => now(),
            ]);
        });

        if ($actor && class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $actor->id,
                $actor->name ?? $actor->email ?? 'super_admin',
                'billing.grace_period_extended',
                'billing',
                $request->ip(),
                [
                    'subscription_id' => $subscription->uuid ?? $subscription->id,
                    'tenant_id' => $subscription->tenant_id,
                    'old_grace_period_ends_at' => $oldGraceEnd,
                    'new_grace_period_ends_at' => $newGraceEnd->toIso8601String(),
                    'reason' => $validated['reason'],
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Grace period extended successfully.',
            'data' => [
                'subscription_id' => (string) ($subscription->uuid ?? $subscription->id),
                'status' => $subscription->status,
                'expires_at' => $subscription->expires_at?->toIso8601String(),
                'grace_period_ends_at' => $newGraceEnd->toIso8601String(),
            ],
        ]);
    }

    /**
     * Fetch expiring (when $cutoff is provided) or overdue (when $cutoff is null) tenant subscriptions.
     */
    private function fetchRadarSubscriptions(Carbon $now, ?Carbon $cutoff)
    {
        $query = DB::table('tenant_subscriptions as ts')
            ->join('tenants as t', 't.id', '=', 'ts.tenant_id')
            ->whereIn('ts.status', $cutoff === null ? ['active', 'trial', 'past_due', 'expired', 'suspended'] : ['active', 'trial', 'past_due'])
            ->whereNotNull('ts.expires_at');

        if ($cutoff !== null) {
            $query->where('ts.expires_at', '>=', $now)
                ->where('ts.expires_at', '<=', $cutoff);
        } else {
            $query->where('ts.expires_at', '<', $now);
        }

        return $query->orderBy('ts.expires_at')->get([
            'ts.id',
            'ts.uuid',
            'ts.tenant_id',
            'ts.plan_name',
            'ts.status',
            'ts.expires_at',
            'ts.grace_period_ends_at',
            'ts.last_reminder_sent_at',
            'ts.last_reminder_type',
            't.uuid as tenant_uuid',
            't.name as tenant_name',
        ]);
    }
}
