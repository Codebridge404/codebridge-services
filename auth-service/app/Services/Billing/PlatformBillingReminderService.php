<?php

namespace App\Services\Billing;

use App\Models\System\PlatformDeliveryLog;
use App\Services\NotificationInboxService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PlatformBillingReminderService
{
    public function sendUpcoming(): int
    {
        $now = now();
        $sent = 0;
        DB::table('tenant_subscriptions')->whereIn('status', ['active', 'trial'])
            ->whereBetween('expires_at', [$now, $now->copy()->addDays(7)->endOfDay()])
            ->chunkById(100, function ($subscriptions) use ($now, &$sent) {
                foreach ($subscriptions as $candidate) {
                    $sent += DB::transaction(function () use ($candidate, $now) {
                        $subscription = DB::table('tenant_subscriptions')->where('id', $candidate->id)->lockForUpdate()->first();
                        $eventType = $this->reminderType($subscription, $now);
                        if ($eventType === null) {
                            return 0;
                        }

                        $expiresAt = Carbon::parse($subscription->expires_at);
                        $days = (int) $now->copy()->startOfDay()->diffInDays($expiresAt->copy()->startOfDay());
                        if (! in_array($days, $subscription->status === 'trial' ? [1, 3] : [1, 3, 7], true)) {
                            return 0;
                        }

                        $key = "billing-reminder:{$subscription->id}:{$expiresAt->timestamp}:{$days}";
                        if (PlatformDeliveryLog::query()->where('idempotency_key', $key)->exists()) {
                            return 0;
                        }

                        $delivery = PlatformDeliveryLog::create([
                            'tenant_id' => $subscription->tenant_id,
                            'direction' => 'outbound',
                            'provider' => 'in_app',
                            'event_type' => $eventType,
                            'status' => 'pending',
                            'attempts' => 0,
                            'source_table' => 'tenant_subscriptions',
                            'source_id' => $subscription->id,
                            'idempotency_key' => $key,
                            'sanitized_payload' => ['expires_at' => $subscription->expires_at],
                        ]);

                        return $this->send($delivery, $subscription, $now) ? 1 : 0;
                    }, 3);
                }
            });

        return $sent;
    }

    public function retry(int $deliveryId, int $actorId): ?PlatformDeliveryLog
    {
        return DB::transaction(function () use ($deliveryId, $actorId) {
            $delivery = PlatformDeliveryLog::query()->where('direction', 'outbound')->where('provider', 'in_app')
                ->where('source_table', 'tenant_subscriptions')->where('status', 'failed')->lockForUpdate()->find($deliveryId);
            if (! $delivery) {
                return null;
            }

            $now = now();
            $subscription = DB::table('tenant_subscriptions')->where('id', $delivery->source_id)->lockForUpdate()->first();
            if ($this->reminderType($subscription, $now) !== $delivery->event_type
                || (int) $subscription->tenant_id !== $delivery->tenant_id
                || $subscription->expires_at !== ($delivery->sanitized_payload['expires_at'] ?? null)) {
                return null;
            }

            $this->send($delivery, $subscription, $now, $actorId);

            return $delivery;
        }, 3);
    }

    private function reminderType(?object $subscription, Carbon $now): ?string
    {
        if (! $subscription?->expires_at || Carbon::parse($subscription->expires_at)->lte($now)) {
            return null;
        }

        return match ($subscription->status) {
            'trial' => 'billing.trial_expiry',
            'active' => 'billing.subscription_renewal',
            default => null,
        };
    }

    private function send(PlatformDeliveryLog $delivery, object $subscription, Carbon $now, ?int $actorId = null): bool
    {
        try {
            $sent = DB::transaction(fn () => NotificationInboxService::dispatch(
                title: $subscription->status === 'trial' ? 'CodeBridge trial ending soon' : 'CodeBridge subscription renewal',
                message: 'Your CodeBridge plan ends on '.Carbon::parse($subscription->expires_at)->toDateString().'. Review your plan in Billing.',
                category: 'billing',
                tenantId: (int) $subscription->tenant_id,
                targetRole: 'organization',
                metadata: ['subscription_id' => $subscription->id, 'delivery_uuid' => $delivery->uuid],
            )) !== null;
        } catch (\Throwable) {
            $sent = false;
        }

        $delivery->update([
            'status' => $sent ? ($actorId ? 'replayed' : 'delivered') : 'failed',
            'attempts' => $delivery->attempts + 1,
            'last_error' => $sent ? null : 'Unable to write to the notification inbox.',
            'replayed_by' => $actorId,
            'replayed_at' => $actorId ? $now : null,
        ]);

        return $sent;
    }
}
