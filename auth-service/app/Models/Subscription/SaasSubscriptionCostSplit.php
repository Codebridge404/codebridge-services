<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 2 - Cost Split Model
 */

namespace App\Models\Subscription;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SaasSubscriptionCostSplit extends Model
{
    use HasFactory;

    protected $table = 'saas_subscription_cost_splits';

    protected $fillable = [
        'tenant_id',
        'saas_subscription_id',
        'target_type',
        'target_id',
        'target_name',
        'split_percentage',
        'allocated_amount',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'saas_subscription_id' => 'integer',
        'target_id' => 'integer',
        'split_percentage' => 'decimal:2',
        'allocated_amount' => 'decimal:2',
    ];

    public function subscription()
    {
        return $this->belongsTo(SaasSubscription::class, 'saas_subscription_id');
    }
}
