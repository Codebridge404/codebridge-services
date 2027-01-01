<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSubscriptionAddon extends Model
{
    protected $table = 'tenant_subscription_addons';

    protected $fillable = [
        'uuid',
        'tenant_id',
        'tenant_subscription_id',
        'subscription_addon_id',
        'quantity',
        'unit_price',
        'total_amount',
        'currency',
        'billing_cycle',
        'status',
        'auto_renew',
        'cancel_at_period_end',
        'starts_at',
        'expires_at',
        'cancelled_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'auto_renew' => 'boolean',
        'cancel_at_period_end' => 'boolean',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function addon(): BelongsTo
    {
        return $this->belongsTo(SubscriptionAddon::class, 'subscription_addon_id');
    }
}
