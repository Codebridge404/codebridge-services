<?php

namespace App\Models\Auth;

use App\Models\Organization\Tenant;
use App\Models\Organization\TenantUser;
use App\Models\Security\ApiClient;
use App\Models\Security\SecurityEvent;
use App\Services\ClientIpResolver;
use App\Services\DeviceDetectorService;
use App\Services\IpThreatDefenseService;
use App\Services\JwtService;
use App\Support\SchemaGuard;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Enterprise User Session Model.
 * Represents a session family tied to user access JWTs and rotating refresh tokens.
 */
class UserSession extends Model
{
    use HasFactory;

    protected $table = 'user_sessions';

    protected $fillable = [
        'uuid',
        'user_id',
        'api_client_id',
        'auth_scope',
        'active_slot_key',
        'tenant_id',
        'user_device_id',
        'personal_access_token_id',
        'device_uuid',
        'device_name',
        'login_ip',
        'ip_address',
        'last_ip_changed_at',
        'user_agent',
        'browser',
        'platform',
        'location',
        'latitude',
        'longitude',
        'location_source',
        'permissions',
        'expires_at',
        'revoked_at',
        'revocation_reason',
        'token_rotation_count',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_ip_changed_at' => 'datetime',
            'token_rotation_count' => 'integer',
        ];
    }

    /**
     * Build the deterministic unique active-session slot key for database-level enforcement.
     */
    public static function computeActiveSlotKey(?int $userId, ?int $userDeviceId, ?int $apiClientId, string $authScope = 'standard'): ?string
    {
        if (! $userId || ! $userDeviceId || ! $apiClientId) {
            return null;
        }

        $normalizedScope = strtolower(trim($authScope)) ?: 'standard';

        return "{$userId}:{$userDeviceId}:{$apiClientId}:{$normalizedScope}";
    }

    /**
     * Chronological IP change history for this session.
     */
    public function ipHistories(): HasMany
    {
        return $this->hasMany(SessionIpHistory::class, 'user_session_id');
    }

    protected static function booted(): void
    {
        static::creating(function (UserSession $session) {
            if (empty($session->uuid)) {
                $session->uuid = (string) Str::uuid();
            }
            if (empty($session->device_uuid)) {
                $session->device_uuid = (string) Str::uuid();
            }
            if (empty($session->expires_at)) {
                $session->expires_at = now()->addDays(30);
            }
            if ($session->permissions === null) {
                $session->permissions = [];
            }
        });
    }

    /**
     * User who owns this session.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * API Client through which this session was established.
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }

    /**
     * Alias for client relationship.
     */
    public function apiClient(): BelongsTo
    {
        return $this->client();
    }

    /**
     * Alias for currentRefreshToken relationship.
     */
    public function activeRefreshToken(): HasOne
    {
        return $this->currentRefreshToken();
    }

    /**
     * Persistent device installation to which this session belongs.
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(UserDevice::class, 'user_device_id');
    }

    /**
     * Tenant workspace context (NULL for account-level session).
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * Tenant user membership record verifying active authorization in workspace.
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(TenantUser::class, 'tenant_id', 'tenant_id')
            ->where('user_id', $this->user_id);
    }

    /**
     * Rotating refresh token lineage for this session family.
     */
    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class, 'session_id');
    }

    /**
     * Current active (unconsumed and unrevoked) refresh token.
     */
    public function currentRefreshToken(): HasOne
    {
        return $this->hasOne(RefreshToken::class, 'session_id')
            ->whereNull('consumed_at')
            ->whereNull('revoked_at')
            ->latest('id');
    }

    /**
     * Scope for active sessions (not revoked, not expired).
     */
    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    /**
     * Scope for specific user.
     */
    public function scopeForUser($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope for specific tenant workspace.
     */
    public function scopeForTenant($query, $tenantId)
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * Check if the session is currently active and unexpired.
     */
    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at && $this->expires_at->isFuture();
    }

    /**
     * Revoke this session family, all child refresh tokens, JWT session cache, and linked PAT.
     */
    public function revoke(string $reason = 'manual_revocation'): void
    {
        DB::transaction(function () use ($reason) {
            $now = Carbon::now();
            $revokePayload = [
                'revoked_at' => $now,
                'revocation_reason' => $reason,
            ];
            if (SchemaGuard::hasColumn('user_sessions', 'active_slot_key')) {
                $revokePayload['active_slot_key'] = null;
            }
            $this->update($revokePayload);

            // Revoke all unconsumed and unrevoked refresh tokens in this session family
            $this->refreshTokens()
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now]);

            if (! empty($this->personal_access_token_id)) {
                DB::table('personal_access_tokens')
                    ->where('id', $this->personal_access_token_id)
                    ->delete();
            }
        });

        if (! empty($this->uuid)) {
            try {
                app(JwtService::class)->revokeSessionUuid((string) $this->uuid);
            } catch (\Throwable) {
                // Safe fall-through if cache is transiently unavailable
            }
        }
    }

    /**
     * Touch session last seen timestamp and client telemetry (throttled via Redis/Cache unless forced or IP changed).
     * Never mutates login_ip (preserved as original login IP).
     * Records IP changes into session_ip_histories and preserves consent-based GPS location distinction.
     */
    public function touchLastSeen(?string $ip = null, ?string $userAgent = null, bool $force = false, int $throttleSeconds = 60, ?Request $request = null, string $eventType = 'ip_changed'): bool
    {
        $now = Carbon::now();
        $effectiveRequest = $request ?? (app()->bound('request') ? request() : null);

        if ($ip === null && $effectiveRequest instanceof Request) {
            $ip = ClientIpResolver::resolve($effectiveRequest);
        }

        $previousIp = $this->ip_address;
        $ipChanged = $ip !== null && $ip !== '' && $ip !== $previousIp;
        $throttleKey = 'session:last_seen_throttle:'.$this->id;

        if (! $force && ! $ipChanged) {
            $cutoff = $now->copy()->subSeconds($throttleSeconds);
            $withinDbWindow = $this->last_seen_at !== null && $this->last_seen_at->gt($cutoff);

            if ($withinDbWindow) {
                return false;
            }

            if ($this->last_seen_at === null) {
                try {
                    if (Cache::has($throttleKey)) {
                        return false;
                    }
                } catch (\Throwable) {
                    // Best-effort cache throttle
                }
            }
        }

        $geo = null;
        if ($ipChanged || ($force && $ip !== null && empty($this->location))) {
            try {
                if ($effectiveRequest instanceof Request) {
                    $geo = app(DeviceDetectorService::class)->resolveDetailedLocation($effectiveRequest);
                }
            } catch (\Throwable) {
                $geo = null;
            }
        }

        $payload = ['last_seen_at' => $now];
        if ($ip !== null && $ip !== '') {
            $payload['ip_address'] = $ip;
        }
        if ($ipChanged && SchemaGuard::hasColumn('user_sessions', 'last_ip_changed_at')) {
            $payload['last_ip_changed_at'] = $now;
        }
        if ($userAgent !== null) {
            $payload['user_agent'] = substr($userAgent, 0, 512);
        }
        if ($geo !== null) {
            // Preserve consent-based GPS location unless explicit new GPS coordinates are provided.
            $existingIsGps = $this->location_source === 'gps';
            $incomingIsGps = ($geo['source'] ?? null) === 'gps';
            if (! $existingIsGps || $incomingIsGps) {
                if (! empty($geo['location']) || $ipChanged) {
                    $payload['location'] = $geo['location'] ?? null;
                }
                if (SchemaGuard::hasColumn('user_sessions', 'location_source') && (! empty($geo['source']) || $ipChanged)) {
                    $payload['location_source'] = $geo['source'] ?? null;
                }
            }
        }
        $this->updateQuietly($payload);

        try {
            Cache::put($throttleKey, $now->timestamp, now()->addSeconds(max(1, $throttleSeconds)));
        } catch (\Throwable) {
            // Best-effort Redis throttle
        }

        if ($ipChanged && SchemaGuard::hasTable('session_ip_histories')) {
            try {
                SessionIpHistory::create([
                    'user_session_id' => $this->id,
                    'user_id' => $this->user_id,
                    'tenant_id' => $this->tenant_id,
                    'previous_ip_address' => $previousIp,
                    'ip_address' => $ip,
                    'location' => $geo['location'] ?? $this->location,
                    'location_source' => $geo['source'] ?? $this->location_source,
                    'user_agent' => $userAgent !== null ? substr($userAgent, 0, 512) : $this->user_agent,
                    'event_type' => $eventType,
                    'observed_at' => $now,
                    'created_at' => $now,
                ]);
            } catch (\Throwable) {
                // Best-effort audit history
            }

            $this->detectSuspiciousNetworkAnomaly($ip, $userAgent, $now);
        }

        if ($this->user_device_id) {
            $devicePayload = ['last_seen_at' => $now];
            if ($ip !== null && $ip !== '') {
                $devicePayload['last_ip'] = $ip;
            }
            if ($geo !== null) {
                $existingIsGps = $this->location_source === 'gps';
                $incomingIsGps = ($geo['source'] ?? null) === 'gps';
                if (! $existingIsGps || $incomingIsGps) {
                    if (! empty($geo['location']) || $ipChanged) {
                        $devicePayload['last_location'] = $geo['location'] ?? null;
                    }
                    if (SchemaGuard::hasColumn('user_devices', 'latitude') && ($geo['latitude'] !== null || $ipChanged)) {
                        $devicePayload['latitude'] = $geo['latitude'] ?? null;
                    }
                    if (SchemaGuard::hasColumn('user_devices', 'longitude') && ($geo['longitude'] !== null || $ipChanged)) {
                        $devicePayload['longitude'] = $geo['longitude'] ?? null;
                    }
                    if (SchemaGuard::hasColumn('user_devices', 'location_source') && (! empty($geo['source']) || $ipChanged)) {
                        $devicePayload['location_source'] = $geo['source'] ?? null;
                    }
                }
            }
            UserDevice::where('id', $this->user_device_id)->update($devicePayload);
        }

        if ($this->personal_access_token_id) {
            $patPayload = ['last_used_at' => $now];
            if ($ip !== null && $ip !== '') {
                $patPayload['ip_address'] = $ip;
            }
            try {
                DB::table('personal_access_tokens')
                    ->where('id', $this->personal_access_token_id)
                    ->update($patPayload);
            } catch (\Throwable) {
                // Best-effort sync
            }
        }

        return true;
    }

    /**
     * Detect suspicious OS switching or rapid IP hopping without revoking ordinary IP changes.
     */
    protected function detectSuspiciousNetworkAnomaly(string $newIp, ?string $userAgent, Carbon $now): void
    {
        try {
            $detector = app(DeviceDetectorService::class);
            $sessionOs = $detector->parseOsFamily($this->user_agent);
            $incomingOs = $userAgent ? $detector->parseOsFamily($userAgent) : 'unknown';

            $osMismatch = $sessionOs !== 'unknown'
                && $incomingOs !== 'unknown'
                && $sessionOs !== $incomingOs;

            $recentIpCount = 0;
            if (SchemaGuard::hasTable('session_ip_histories')) {
                $recentIpCount = SessionIpHistory::where('user_session_id', $this->id)
                    ->where('observed_at', '>=', $now->copy()->subMinutes(10))
                    ->distinct('ip_address')
                    ->count('ip_address');
            }

            $rapidIpHopping = $recentIpCount >= 5;

            if (! $osMismatch && ! $rapidIpHopping) {
                return;
            }

            $eventType = $osMismatch ? 'session_os_anomaly_detected' : 'session_rapid_ip_hopping';
            $summary = $osMismatch
                ? "Suspicious OS change on active session ({$sessionOs} -> {$incomingOs}) from IP {$newIp}"
                : "Rapid IP hopping detected on active session ({$recentIpCount} distinct IPs in 10 minutes, latest {$newIp})";

            if (SchemaGuard::hasTable('security_events')) {
                SecurityEvent::record(
                    eventType: $eventType,
                    ruleCode: $osMismatch ? 'SEC_SESSION_OS_ANOMALY' : 'SEC_SESSION_IP_HOPPING',
                    summary: $summary,
                    severity: 'high',
                    outcome: 'flagged',
                    confidence: 'confirmed',
                    userId: $this->user_id,
                    tenantId: $this->tenant_id,
                    metadata: [
                        'client_ip' => $newIp,
                        'session_os' => $sessionOs,
                        'incoming_os' => $incomingOs,
                        'recent_distinct_ips_10m' => $recentIpCount,
                    ],
                    sessionRefHash: hash('sha256', (string) $this->uuid),
                    statusCode: 200
                );
            }

            self::dispatchRateLimitedTelegramAlert($this->tenant_id, $eventType, $summary, $newIp);
        } catch (\Throwable) {
            // Never disrupt authenticated traffic on telemetry failures
        }
    }

    /**
     * Dispatch a rate-limited Telegram security alert via the configured security alert provider.
     */
    public static function dispatchRateLimitedTelegramAlert(?int $tenantId, string $eventType, string $summary, ?string $ip = null): void
    {
        try {
            $throttleKey = 'telegram_session_alert_'.md5($eventType.'_'.($tenantId ?? 'platform').'_'.($ip ?? 'none'));
            if (Cache::has($throttleKey)) {
                return;
            }
            Cache::put($throttleKey, true, now()->addSeconds(60));

            $provider = IpThreatDefenseService::resolveSecurityAlertProvider($tenantId);
            if (! $provider) {
                return;
            }

            $creds = $provider->getDecryptedCredentials();
            $token = $creds['bot_token'] ?? ($creds['token'] ?? null);
            $chatId = $creds['chat_id'] ?? ($provider->settings['default_chat_id'] ?? null);
            if (empty($token) || empty($chatId)) {
                return;
            }

            $safeEvent = htmlspecialchars(strtoupper(str_replace('_', ' ', $eventType)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeSummary = htmlspecialchars($summary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeIp = htmlspecialchars((string) ($ip ?? 'unknown'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $time = now()->toDateTimeString();

            Http::timeout(3)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => "⚠️ <b>CodeBridge Session Security Alert</b>\n\n"
                    ."• <b>Event:</b> <code>{$safeEvent}</code>\n"
                    ."• <b>IP:</b> <code>{$safeIp}</code>\n"
                    ."• <b>Details:</b> {$safeSummary}\n"
                    ."• <b>Timestamp:</b> {$time}",
                'parse_mode' => 'HTML',
            ]);
        } catch (\Throwable) {
            // Never log bot token or block auth flow
        }
    }
}
