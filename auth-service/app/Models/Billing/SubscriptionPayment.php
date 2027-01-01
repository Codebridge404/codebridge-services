<?php

namespace App\Models\Billing;

use App\Models\Organization\TenantSubscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SubscriptionPayment extends Model
{
    protected $table = 'subscription_payments';

    protected $fillable = [
        'uuid',
        'tenant_subscription_id',
        'provider_account_id',
        'merchant_reference',
        'tran_id',
        'bank_ref',
        'expected_amount',
        'expected_currency',
        'paid_amount',
        'paid_currency',
        'status',
        'paid_at',
        'verified_at',
        'applied_at',
        'expires_at',
    ];

    protected $casts = [
        'expected_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'verified_at' => 'datetime',
        'applied_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (SubscriptionPayment $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function tenantSubscription(): BelongsTo
    {
        return $this->belongsTo(TenantSubscription::class, 'tenant_subscription_id');
    }

    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentProviderAccount::class, 'provider_account_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SubscriptionPaymentItem::class, 'subscription_payment_id');
    }
}
