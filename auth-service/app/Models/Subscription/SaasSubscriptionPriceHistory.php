<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 2 - Price History Model
 */

namespace App\Models\Subscription;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SaasSubscriptionPriceHistory extends Model
{
    use HasFactory;

    protected $table = 'saas_subscription_price_histories';

    protected $fillable = [
        'tenant_id',
        'saas_subscription_id',
        'old_amount',
        'new_amount',
        'currency',
        'variance_pct',
        'source',
        'recorded_at',
        'changed_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'saas_subscription_id' => 'integer',
        'old_amount' => 'decimal:2',
        'new_amount' => 'decimal:2',
        'variance_pct' => 'decimal:2',
        'recorded_at' => 'datetime',
    ];

    public function subscription()
    {
        return $this->belongsTo(SaasSubscription::class, 'saas_subscription_id');
    }
}
