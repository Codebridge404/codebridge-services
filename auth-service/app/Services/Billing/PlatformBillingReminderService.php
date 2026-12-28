<?php

namespace App\Services\Billing;

use App\Models\System\PlatformDeliveryLog;
use App\Services\NotificationInboxService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PlatformBillingReminderService
{
    private const OVERDUE = 'billing.subscription_overdue';

    public function sendUpcoming(): int
    {
        $now = now();
        $sent = 0;
        DB::table('tenant_subscriptions')
            ->where(function ($query) use ($now) {
                $query->where(fn ($upcoming) => $upcoming->whereIn('status', ['active', 'trial'])
                    ->whereBetween('expires_at', [$now, $now->copy()->addDays(7)->endOfDay()]));
                if (config('billing.overdue_reminders')) {
                    $query->orWhere(fn ($overdue) => $overdue->where('status', 'past_due')
                        ->where('expires_at', '<=', $now)
                        ->where('grace_period_ends_at', '>', $now));
                }
            })
            ->select('id')
            ->chunkById(100, function ($subscriptions) use (&$sent) {
                foreach ($subscriptions as $candidate) {
                    $sent += DB::transaction(function () use ($candidate) {
                        $subscription = DB::table('tenant_subscriptions')->where('id', $candidate->id)->lockForUpdate()->first();
                        $now = now();
                        $eventType = $this->reminderType($subscription, $now);
                        if ($eventType === null) {
                            return 0;
                        }

                        $expiresAt = Carbon::parse($subscription->expires_at);
                        $payload = ['expires_at' => $subscription->expires_at];
                        if ($eventType === self::OVERDUE) {
                            $day = $this->graceDay($expiresAt, $now);
                            $slot = "overdue-{$day}";
                            $payload['grace_day'] = $day;
                            $payload['grace_period_ends_at'] = $subscription->grace_period_ends_at;
                        } else {
                            $slot = (int) $now->copy()->startOfDay()->diffInDays($expiresAt->copy()->startOfDay());
                            if (! in_array($slot, $subscription->status === 'trial' ? [1, 3] : [1, 3, 7], true)) {
                                return 0;
                            }
                        }

                        $key = "billing-reminder:{$subscription->id}:{$expiresAt->timestamp}:{$slot}";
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
                            'sanitized_payload' => $payload,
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

            $subscription = DB::table('tenant_subscriptions')->where('id', $delivery->source_id)->lockForUpdate()->first();
            $now = now();
            if (! $subscription || $this->reminderType($subscription, $now) !== $delivery->event_type
                || (int) $subscription->tenant_id !== $delivery->tenant_id
                || $subscription->expires_at !== ($delivery->sanitized_payload['expires_at'] ?? null)) {
                return null;
            }
            if ($delivery->event_type === self::OVERDUE
                && ($this->graceDay(Carbon::parse($subscription->expires_at), $now) !== ($delivery->sanitized_payload['grace_day'] ?? null)
                    || $subscription->grace_period_ends_at !== ($delivery->sanitized_payload['grace_period_ends_at'] ?? null))) {
                return null;
            }

            $this->send($delivery, $subscription, $now, $actorId);

            return $delivery;
        }, 3);
    }

    private function reminderType(?object $subscription, Carbon $now): ?string
    {
        if (! $subscription?->expires_at) {
            return null;
        }

        $expiresAt = Carbon::parse($subscription->expires_at);
        if ($expiresAt->lte($now)) {
            return config('billing.overdue_reminders') && $subscription->status === 'past_due'
                && $subscription->grace_period_ends_at && Carbon::parse($subscription->grace_period_ends_at)->gt($now)
                && in_array($this->graceDay($expiresAt, $now), [1, 7, 12, 14], true)
                ? self::OVERDUE : null;
        }

        return match ($subscription->status) {
            'trial' => 'billing.trial_expiry',
            'active' => 'billing.subscription_renewal',
            default => null,
        };
    }

    private function graceDay(Carbon $expiresAt, Carbon $now): int
    {
        // The first 24 hours are day 1. Day 14 ends at the default cutoff.
        return 1 + intdiv($now->timestamp - $expiresAt->timestamp, 86400);
    }

    private function send(PlatformDeliveryLog $delivery, object $subscription, Carbon $now, ?int $actorId = null): bool
    {
        $title = $subscription->status === 'trial' ? 'CodeBridge trial ending soon' : 'CodeBridge subscription renewal';
        $message = 'Your CodeBridge plan ends on '.Carbon::parse($subscription->expires_at)->toDateString().'. Review your plan in Billing.';
        if ($delivery->event_type === self::OVERDUE) {
            $title = 'CodeBridge subscription overdue';
            $deadline = Carbon::parse($subscription->grace_period_ends_at)->utc()->toDateTimeString();
            $message = "Renew your overdue plan in Billing before {$deadline} UTC to avoid losing access.";
        }

        try {
            $sent = DB::transaction(fn () => NotificationInboxService::dispatch(
                title: $title,
                message: $message,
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
