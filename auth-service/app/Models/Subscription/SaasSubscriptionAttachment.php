<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 2 - Attachment Model
 */

namespace App\Models\Subscription;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SaasSubscriptionAttachment extends Model
{
    use HasFactory;

    protected $table = 'saas_subscription_attachments';

    protected $fillable = [
        'uuid',
        'tenant_id',
        'saas_subscription_id',
        'file_name',
        'file_path',
        'mime_type',
        'file_size',
        'document_type',
        'uploaded_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'saas_subscription_id' => 'integer',
        'file_size' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (SaasSubscriptionAttachment $attachment): void {
            if (empty($attachment->uuid)) {
                $attachment->uuid = (string) Str::uuid();
            }
        });
    }

    public function subscription()
    {
        return $this->belongsTo(SaasSubscription::class, 'saas_subscription_id');
    }
}
