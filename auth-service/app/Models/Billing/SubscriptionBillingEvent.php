<?php

namespace App\Models\Billing;

use App\Models\Organization\TenantSubscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionBillingEvent extends Model
{
    public $timestamps = false;

    protected $table = 'subscription_billing_events';

    protected $fillable = [
        'tenant_subscription_id',
        'subscription_payment_id',
        'event_type',
        'amount',
        'currency',
        'old_values',
        'new_values',
        'triggered_by',
        'created_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'old_values' => 'array',
        'new_values' => 'array',
        'created_at' => 'datetime',
    ];

    public function tenantSubscription(): BelongsTo
    {
        return $this->belongsTo(TenantSubscription::class, 'tenant_subscription_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }
}
