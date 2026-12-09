<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class PlatformPromoCode extends Model
{
    protected $table = 'platform_promo_codes';

    protected $fillable = [
        'uuid',
        'code',
        'name',
        'description',
        'discount_type',
        'discount_value',
        'currency',
        'eligible_plan_ids',
        'starts_at',
        'expires_at',
        'max_total_uses',
        'max_uses_per_tenant',
        'times_used',
        'applies_to_renewals',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'discount_value' => 'decimal:2',
        'eligible_plan_ids' => 'array',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'max_total_uses' => 'integer',
        'max_uses_per_tenant' => 'integer',
        'times_used' => 'integer',
        'applies_to_renewals' => 'boolean',
        'is_active' => 'boolean',
        'created_by' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (PlatformPromoCode $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
            $model->code = strtoupper(trim((string) $model->code));
        });
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(PlatformPromoRedemption::class, 'promo_code_id');
    }
}
