<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - Notification Log Model
 */

namespace App\Models\Subscription;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SaasSubscriptionNotificationLog extends Model
{
    use HasFactory;

    protected $table = 'saas_subscription_notification_logs';

    protected $fillable = [
        'tenant_id',
        'saas_subscription_id',
        'channel',
        'alert_type',
        'target_date',
        'idempotency_key',
        'status',
        'payload',
        'sent_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'saas_subscription_id' => 'integer',
        'target_date' => 'date',
        'payload' => 'array',
        'sent_at' => 'datetime',
    ];

    public function subscription()
    {
        return $this->belongsTo(SaasSubscription::class, 'saas_subscription_id');
    }
}
