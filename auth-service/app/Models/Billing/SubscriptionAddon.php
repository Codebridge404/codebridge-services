<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;

class SubscriptionAddon extends Model
{
    protected $table = 'subscription_addons';

    protected $fillable = [
        'uuid',
        'name',
        'code',
        'resource_type',
        'units_per_quantity',
        'monthly_price',
        'annual_price',
        'currency',
        'is_active',
    ];

    protected $casts = [
        'units_per_quantity' => 'integer',
        'monthly_price' => 'decimal:2',
        'annual_price' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
