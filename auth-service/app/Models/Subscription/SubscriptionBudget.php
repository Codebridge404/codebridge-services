<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 2 - Subscription Budget Model
 */

namespace App\Models\Subscription;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SubscriptionBudget extends Model
{
    use HasFactory;

    protected $table = 'subscription_budgets';

    protected $fillable = [
        'tenant_id',
        'budget_amount',
        'currency',
        'period',
        'warning_threshold_pct',
        'is_enforced',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'budget_amount' => 'decimal:2',
        'warning_threshold_pct' => 'decimal:2',
        'is_enforced' => 'boolean',
    ];

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }
}
