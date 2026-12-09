<?php

namespace App\Models\Billing;

use App\Models\Organization\Tenant;
use App\Models\Organization\TenantSubscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PlatformPromoRedemption extends Model
{
    protected $table = 'platform_promo_redemptions';

    protected $fillable = [
        'uuid',
        'promo_code_id',
        'tenant_id',
        'tenant_subscription_id',
        'subscription_payment_id',
        'discount_amount',
        'currency',
        'status',
        'redeemed_at',
    ];

    protected $casts = [
        'discount_amount' => 'decimal:2',
        'redeemed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (PlatformPromoRedemption $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PlatformPromoCode::class, 'promo_code_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function tenantSubscription(): BelongsTo
    {
        return $this->belongsTo(TenantSubscription::class, 'tenant_subscription_id');
    }

    public function subscriptionPayment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }
}
