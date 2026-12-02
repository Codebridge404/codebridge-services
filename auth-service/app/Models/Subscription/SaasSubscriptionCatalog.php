<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - SaaS Subscription Catalog Model
 */

namespace App\Models\Subscription;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SaasSubscriptionCatalog extends Model
{
    use HasFactory;

    protected $table = 'saas_subscription_catalog';

    protected $fillable = [
        'name',
        'domain',
        'logo_url',
        'category',
        'cancellation_url',
        'default_interval',
        'is_verified',
    ];

    protected $casts = [
        'is_verified' => 'boolean',
    ];
}
