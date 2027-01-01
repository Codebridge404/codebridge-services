<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPaymentItem extends Model
{
    public $timestamps = false;

    protected $table = 'subscription_payment_items';

    protected $fillable = [
        'subscription_payment_id',
        'tenant_subscription_addon_id',
        'item_type',
        'description',
        'quantity',
        'unit_price',
        'total_amount',
        'currency',
        'created_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'created_at' => 'datetime',
    ];
}
