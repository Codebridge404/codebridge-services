<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class PaymentProviderAccount extends Model
{
    protected $table = 'payment_provider_accounts';

    protected $fillable = [
        'uuid',
        'name',
        'provider',
        'merchant_id',
        'environment',
        'api_base_url',
        'api_key_encrypted',
        'rsa_public_key',
        'rsa_private_key_encrypted',
        'webhook_secret_encrypted',
        'is_active',
    ];

    protected $hidden = [
        'api_key_encrypted',
        'rsa_private_key_encrypted',
        'webhook_secret_encrypted',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (PaymentProviderAccount $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class, 'provider_account_id');
    }
}
