<?php

namespace App\Models\Organization;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TenantSubscription extends Model
{
    use HasFactory;

    protected $table = 'tenant_subscriptions';

    protected $fillable = [
        'uuid',
        'tenant_id',
        'plan_id',
        'promo_code_id',
        'plan_name',
        'billing_cycle',
        'agreed_price',
        'discount_amount',
        'price',
        'currency',
        'status',
        'starts_at',
        'expires_at',
        'grace_period_ends_at',
        'last_reminder_sent_at',
        'last_reminder_type',
        'notes',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'plan_id' => 'integer',
        'promo_code_id' => 'integer',
        'agreed_price' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'price' => 'decimal:2',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'grace_period_ends_at' => 'datetime',
        'last_reminder_sent_at' => 'datetime',
    ];

    /**
     * Get the tenant that owns this subscription.
     */
    public function scopePreferred($query)
    {
        return $query->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'trial' THEN 1 WHEN 'past_due' THEN 2 WHEN 'pending' THEN 4 ELSE 3 END")
            ->orderByDesc('id');
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * Scope a query to only include active subscriptions.
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
