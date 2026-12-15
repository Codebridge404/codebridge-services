<?php

namespace App\Models\System;

use App\Support\LogRedactor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PlatformDeliveryLog extends Model
{
    protected $table = 'platform_delivery_logs';

    protected $fillable = [
        'uuid',
        'tenant_id',
        'direction',
        'provider',
        'event_type',
        'status',
        'attempts',
        'latency_ms',
        'http_status',
        'destination_masked',
        'sanitized_payload',
        'last_error',
        'source_table',
        'source_id',
        'idempotency_key',
        'request_id',
        'trace_id',
        'replayed_by',
        'replayed_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'attempts' => 'integer',
        'latency_ms' => 'integer',
        'http_status' => 'integer',
        'sanitized_payload' => 'array',
        'source_id' => 'integer',
        'replayed_by' => 'integer',
        'replayed_at' => 'datetime',
    ];

    public function getSanitizedPayloadAttribute(?string $value): ?array
    {
        $payload = $value === null ? null : json_decode($value, true);

        return is_array($payload) ? LogRedactor::sanitizeArray($payload) : null;
    }

    protected static function booted(): void
    {
        static::creating(function (PlatformDeliveryLog $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }
}
