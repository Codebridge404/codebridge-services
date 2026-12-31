<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionRefundRequest extends Model
{
    protected $table = 'subscription_refund_requests';

    protected $fillable = [
        'uuid',
        'refund_reference',
        'tenant_id',
        'tenant_subscription_id',
        'subscription_payment_id',
        'requested_by',
        'refund_type',
        'original_amount',
        'requested_amount',
        'approved_amount',
        'refunded_amount',
        'currency',
        'reason',
        'details',
        'status',
        'provider_reference',
        'admin_notes',
        'rejection_reason',
        'idempotency_key',
        'reviewed_by',
        'reviewed_at',
        'processed_at',
        'completed_at',
    ];

    protected $casts = [
        'original_amount' => 'decimal:2',
        'requested_amount' => 'decimal:2',
        'approved_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'reviewed_at' => 'datetime',
        'processed_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }
}
