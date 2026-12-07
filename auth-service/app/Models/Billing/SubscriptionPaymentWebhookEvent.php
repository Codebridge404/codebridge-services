<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionPaymentWebhookEvent extends Model
{
    protected $table = 'subscription_payment_webhook_events';

    protected $fillable = [
        'provider_account_id',
        'subscription_payment_id',
        'event_id',
        'event_type',
        'payload',
        'signature',
        'status',
        'attempts',
        'processed_at',
        'error_message',
    ];

    protected $hidden = [
        'signature',
    ];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'processed_at' => 'datetime',
    ];

    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentProviderAccount::class, 'provider_account_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }
}
