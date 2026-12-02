<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - SaaS Subscription Model
 */

namespace App\Models\Subscription;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class SaasSubscription extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'saas_subscriptions';

    protected $fillable = [
        'uuid',
        'tenant_id',
        'outlet_id',
        'catalog_id',
        'name',
        'vendor_domain',
        'logo_url',
        'category',
        'amount',
        'currency',
        'billing_interval',
        'billing_anchor_day',
        'start_date',
        'next_renewal_date',
        'trial_ends_at',
        'payment_method',
        'seats_purchased',
        'seats_assigned',
        'rating',
        'status',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'outlet_id' => 'integer',
        'catalog_id' => 'integer',
        'amount' => 'decimal:2',
        'billing_anchor_day' => 'integer',
        'start_date' => 'date',
        'next_renewal_date' => 'date',
        'trial_ends_at' => 'date',
        'seats_purchased' => 'integer',
        'seats_assigned' => 'integer',
        'rating' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (SaasSubscription $subscription): void {
            if (empty($subscription->uuid)) {
                $subscription->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * Scope query strictly to a single tenant.
     */
    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function catalog()
    {
        return $this->belongsTo(SaasSubscriptionCatalog::class, 'catalog_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function notificationLogs()
    {
        return $this->hasMany(SaasSubscriptionNotificationLog::class, 'saas_subscription_id');
    }

    public function priceHistories()
    {
        return $this->hasMany(SaasSubscriptionPriceHistory::class, 'saas_subscription_id')->orderByDesc('recorded_at');
    }

    public function costSplits()
    {
        return $this->hasMany(SaasSubscriptionCostSplit::class, 'saas_subscription_id');
    }

    public function attachments()
    {
        return $this->hasMany(SaasSubscriptionAttachment::class, 'saas_subscription_id')->orderByDesc('created_at');
    }
}
