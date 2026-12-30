<?php

namespace App\Models\Auth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SessionIpHistory extends Model
{
    public $timestamps = false;

    protected $table = 'session_ip_histories';

    protected $fillable = [
        'user_session_id',
        'user_id',
        'tenant_id',
        'previous_ip_address',
        'ip_address',
        'location',
        'location_source',
        'user_agent',
        'event_type',
        'observed_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'observed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'user_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeOlderThan($query, int $days)
    {
        return $query->where('observed_at', '<', Carbon::now()->subDays(max(1, $days)));
    }
}
