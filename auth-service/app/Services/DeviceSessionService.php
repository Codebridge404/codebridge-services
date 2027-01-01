<?php

namespace App\Services;

use App\Models\Auth\RefreshToken;
use App\Models\Auth\SessionIpHistory;
use App\Models\Auth\User;
use App\Models\Auth\UserDevice;
use App\Models\Auth\UserSession;
use App\Models\Security\SecurityEvent;
use App\Support\SchemaGuard;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Unified Device Identity & Multi-Session Governance Service.
 *
 * Manages persistent per-user device installations (via HttpOnly cookie for Web
 * and validated X-Device-Id for native/Flutter apps), concurrent-safe device
 * registration, login IP history vs. latest IP tracking, and grouped device
 * listing/revocation.
 */
class DeviceSessionService
{
    public const DEVICE_COOKIE_NAME = 'cb_device_id';

    public const HOST_DEVICE_COOKIE_NAME = '__Host-cb_device_id';

    public function __construct(
        protected DeviceDetectorService $detector,
        protected JwtService $jwtService,
    ) {}

    /**
     * Resolve and validate the incoming installation identifier, preferring the
     * server-issued HttpOnly cookie over client-supplied headers, or generate
     * a new 256-bit cryptographically random server-issued identifier.
     *
     * Client-supplied IDs are never trusted as authentication credentials and are
     * always bound to the authenticated user_id + OS family.
     *
     * @return array{identifier: string, issue_cookie: bool, source: string}
     */
    public function resolveDeviceIdentifier(Request $request): array
    {
        // 1. Prefer server-issued HttpOnly device cookie
        $cookieId = $request->cookie(self::HOST_DEVICE_COOKIE_NAME)
            ?? $request->cookie(self::DEVICE_COOKIE_NAME);
        if (is_string($cookieId) && $this->isValidIdentifierFormat($cookieId)) {
            return [
                'identifier' => trim($cookieId),
                'issue_cookie' => true,
                'source' => 'cookie',
            ];
        }

        // 2. Fallback to validated client-supplied header (native/Flutter/API clients)
        $headerId = $request->header('X-Device-Id')
            ?? $request->input('device_uuid')
            ?? $request->input('device_id');

        if (is_string($headerId) && $this->isValidIdentifierFormat($headerId)) {
            return [
                'identifier' => trim($headerId),
                'issue_cookie' => true,
                'source' => 'header',
            ];
        }

        // 3. Server-generated 256-bit random identifier
        return [
            'identifier' => bin2hex(random_bytes(32)),
            'issue_cookie' => true,
            'source' => 'server_generated',
        ];
    }

    /**
     * Validate installation identifier format (printable ASCII, 16..128 chars).
     */
    public function isValidIdentifierFormat(string $value): bool
    {
        $trimmed = trim($value);
        $len = strlen($trimmed);

        return $len >= 16 && $len <= 128 && preg_match('/^[A-Za-z0-9._:-]+$/', $trimmed) === 1;
    }

    /**
     * Build a persistent HttpOnly device installation cookie.
     */
    public function buildDeviceCookie(string $rawIdentifier, Request $request): Cookie
    {
        $secure = $request->isSecure() || (bool) config('session.secure', false);
        $sameSite = (string) config('session.same_site', 'lax');
        $originHost = parse_url((string) $request->header('Origin', ''), PHP_URL_HOST);
        if ($secure && is_string($originHost) && $originHost !== '' && strcasecmp($originHost, $request->getHost()) !== 0) {
            $sameSite = 'none';
        }
        $domain = config('session.domain');
        $resolvedDomain = is_string($domain) && $domain !== '' ? $domain : null;
        $cookieName = ($secure && $resolvedDomain === null)
            ? self::HOST_DEVICE_COOKIE_NAME
            : self::DEVICE_COOKIE_NAME;

        return cookie(
            name: $cookieName,
            value: $rawIdentifier,
            minutes: 60 * 24 * 365,
            path: '/',
            domain: $resolvedDomain,
            secure: $secure,
            httpOnly: true,
            raw: false,
            sameSite: $sameSite ?: 'lax'
        );
    }

    /**
     * Build an HttpOnly refresh token cookie (__Host-cb_refresh over HTTPS, cb_refresh on local HTTP).
     */
    public function buildRefreshTokenCookie(string $refreshToken, Request $request): Cookie
    {
        $secure = $request->isSecure() || (bool) config('session.secure', false);
        $cookieName = $secure ? '__Host-cb_refresh' : 'cb_refresh';
        $sameSite = (string) config('session.same_site', 'lax');
        $originHost = parse_url((string) $request->header('Origin', ''), PHP_URL_HOST);
        if ($secure && is_string($originHost) && $originHost !== '' && strcasecmp($originHost, $request->getHost()) !== 0) {
            $sameSite = 'none';
        }
        $ttlMinutes = max(60, (int) config('auth.refresh_token_ttl_minutes', 60 * 24 * 30));

        return cookie(
            name: $cookieName,
            value: $refreshToken,
            minutes: $ttlMinutes,
            path: '/',
            domain: null,
            secure: $secure,
            httpOnly: true,
            raw: false,
            sameSite: $sameSite ?: 'lax'
        );
    }

    /**
     * Infer coarse device type from User-Agent / device name.
     */
    public function inferDeviceType(?string $userAgent, string $deviceName): string
    {
        $ua = strtolower((string) $userAgent);
        $name = strtolower($deviceName);

        if (str_contains($ua, 'ipad') || str_contains($name, 'ipad') || str_contains($name, 'tablet')) {
            return 'tablet';
        }
        if (str_contains($ua, 'iphone') || str_contains($ua, 'android') || str_contains($ua, 'mobile') || str_contains($name, 'iphone')) {
            return 'mobile';
        }
        if (str_contains($name, 'pos') || str_contains($name, 'kiosk') || str_contains($name, 'terminal')) {
            return 'pos';
        }

        return 'desktop';
    }

    /**
     * Concurrent-safe find-or-create for a user's persistent device installation.
     * Prevents cross-OS device merging (e.g., Android vs macOS sharing a copied X-Device-Id or cookie).
     */
    public function findOrCreateDevice(
        User $user,
        string $rawIdentifier,
        Request $request,
        ?string $explicitDeviceName = null
    ): UserDevice {
        $baseHash = hash('sha256', $rawIdentifier);
        $userAgent = (string) ($request->userAgent() ?? '');
        $deviceName = substr($explicitDeviceName ?: $this->detector->parseDeviceName($userAgent), 0, 100);
        $browser = $this->detector->parseBrowser($userAgent);
        $platform = $this->detector->parsePlatform($userAgent);
        $osFamily = $this->detector->parseOsFamily($userAgent);
        $geo = $this->detector->resolveDetailedLocation($request);
        $location = $geo['location'];
        $deviceType = $this->inferDeviceType($userAgent, $deviceName);
        $ip = ClientIpResolver::resolve($request);
        $now = Carbon::now();

        $attributes = [
            'device_name' => $deviceName,
            'device_type' => $deviceType,
            'browser' => $browser,
            'platform' => $platform,
            'last_ip' => $ip,
            'last_seen_at' => $now,
        ];
        if (SchemaGuard::hasColumn('user_devices', 'os_family')) {
            $attributes['os_family'] = $osFamily;
        }
        if (! empty($location)) {
            $attributes['last_location'] = $location;
        }
        if ($geo['latitude'] !== null && SchemaGuard::hasColumn('user_devices', 'latitude')) {
            $attributes['latitude'] = $geo['latitude'];
        }
        if ($geo['longitude'] !== null && SchemaGuard::hasColumn('user_devices', 'longitude')) {
            $attributes['longitude'] = $geo['longitude'];
        }
        if (! empty($geo['source']) && SchemaGuard::hasColumn('user_devices', 'location_source')) {
            $attributes['location_source'] = $geo['source'];
        }

        $identifierHash = $baseHash;
        $device = UserDevice::where('user_id', $user->id)
            ->where('identifier_hash', $baseHash)
            ->first();

        // Prevent merging distinct OS families (e.g., Android vs macOS) onto the same UserDevice
        if ($device) {
            $existingOs = $device->os_family ?: $this->detector->parseOsFamily((string) $device->platform);
            if ($existingOs !== 'unknown' && $osFamily !== 'unknown' && $existingOs !== $osFamily) {
                try {
                    if (SchemaGuard::hasTable('security_events')) {
                        SecurityEvent::record(
                            eventType: 'device_os_mismatch_separated',
                            ruleCode: 'SEC_DEVICE_OS_MISMATCH',
                            summary: "Prevented cross-OS device merge ({$existingOs} vs {$osFamily}) for user #{$user->id}",
                            severity: 'medium',
                            outcome: 'flagged',
                            confidence: 'confirmed',
                            userId: $user->id,
                            tenantId: $user->tenant_id,
                            request: $request,
                            metadata: [
                                'existing_os' => $existingOs,
                                'incoming_os' => $osFamily,
                                'client_ip' => $ip,
                            ],
                            statusCode: 200
                        );
                    }
                } catch (\Throwable) {
                    // Best-effort telemetry
                }

                $identifierHash = hash('sha256', $rawIdentifier.'|os:'.$osFamily);
                $device = UserDevice::where('user_id', $user->id)
                    ->where('identifier_hash', $identifierHash)
                    ->first();
            }
        }

        if (! $device) {
            try {
                $device = UserDevice::create(array_merge($attributes, [
                    'user_id' => $user->id,
                    'identifier_hash' => $identifierHash,
                ]));

                return $device;
            } catch (UniqueConstraintViolationException|QueryException $e) {
                $device = UserDevice::where('user_id', $user->id)
                    ->where('identifier_hash', $identifierHash)
                    ->first();

                if (! $device) {
                    throw $e;
                }
            }
        }

        if ($ip !== null && $ip !== $device->last_ip && empty($location)) {
            $attributes['last_location'] = null;
            if (SchemaGuard::hasColumn('user_devices', 'latitude')) {
                $attributes['latitude'] = null;
            }
            if (SchemaGuard::hasColumn('user_devices', 'longitude')) {
                $attributes['longitude'] = null;
            }
            if (SchemaGuard::hasColumn('user_devices', 'location_source')) {
                $attributes['location_source'] = null;
            }
        }

        $device->update($attributes);

        return $device;
    }

    /**
     * Create a new authenticated session linked to the persistent UserDevice,
     * enforcing at most ONE active session per (user, device, application, auth_scope),
     * securely revoking any superseded active session & refresh token family inside
     * a locked transaction, and recording initial IP history.
     *
     * @param  array<int, string>  $permissions
     * @param  array<int, string>  $amr
     * @return array{
     *     device: UserDevice,
     *     session: UserSession,
     *     access_token: string,
     *     refresh_token: string,
     *     pat: mixed,
     *     cookie: ?Cookie
     * }
     */
    public function createAuthenticatedSession(
        User $user,
        object $client,
        Request $request,
        ?int $tenantId,
        array $permissions,
        array $amr = ['pwd'],
        bool $createPat = true,
        string $authScope = 'standard'
    ): array {
        $resolved = $this->resolveDeviceIdentifier($request);
        $explicitName = $request->input('device_name');
        $device = $this->findOrCreateDevice(
            $user,
            $resolved['identifier'],
            $request,
            is_string($explicitName) && $explicitName !== '' ? $explicitName : null
        );

        $userAgent = substr((string) ($request->userAgent() ?? ''), 0, 512);
        $ip = ClientIpResolver::resolve($request);
        $now = Carbon::now();
        $normalizedScope = strtolower(trim($authScope)) ?: 'standard';
        $slotKey = UserSession::computeActiveSlotKey($user->id, $device->id, (int) $client->id, $normalizedScope);

        $createInTransaction = function () use (
            $user,
            $client,
            $device,
            $tenantId,
            $permissions,
            $createPat,
            $userAgent,
            $ip,
            $now,
            $normalizedScope,
            $slotKey
        ): array {
            $revokedSessionUuids = [];

            $txResult = DB::transaction(function () use (
                $user,
                $client,
                $device,
                $tenantId,
                $permissions,
                $createPat,
                $userAgent,
                $ip,
                $now,
                $normalizedScope,
                $slotKey,
                &$revokedSessionUuids
            ): array {
                // 1. Lock and revoke any existing active sessions for the same (user, device, client, auth_scope)
                $existingQuery = UserSession::where('user_id', $user->id)
                    ->where('user_device_id', $device->id)
                    ->where('api_client_id', $client->id)
                    ->whereNull('revoked_at');

                if (SchemaGuard::hasColumn('user_sessions', 'auth_scope')) {
                    $existingQuery->where('auth_scope', $normalizedScope);
                }

                $supersededSessions = $existingQuery->lockForUpdate()->get();
                foreach ($supersededSessions as $oldSession) {
                    $revokeData = [
                        'revoked_at' => $now,
                        'revocation_reason' => 'superseded_by_new_login',
                    ];
                    if (SchemaGuard::hasColumn('user_sessions', 'active_slot_key')) {
                        $revokeData['active_slot_key'] = null;
                    }
                    $oldSession->update($revokeData);

                    $oldSession->refreshTokens()
                        ->whereNull('revoked_at')
                        ->update(['revoked_at' => $now]);

                    if (! empty($oldSession->personal_access_token_id)) {
                        DB::table('personal_access_tokens')
                            ->where('id', $oldSession->personal_access_token_id)
                            ->delete();
                    }

                    if (! empty($oldSession->uuid)) {
                        $revokedSessionUuids[] = (string) $oldSession->uuid;
                    }
                }

                // 2. Issue optional Sanctum PAT for backward compatibility
                $pat = null;
                if ($createPat) {
                    $patExpiresAt = $now->copy()->addSeconds($this->jwtService->getRefreshTtlSeconds());
                    $tokenResult = $user->createToken($device->device_name, ['*'], $patExpiresAt);
                    $pat = $tokenResult->accessToken;
                    $this->jwtService->bindSession($pat);

                    $tokenMetadata = [
                        'ip_address' => $ip,
                        'user_agent' => substr($userAgent, 0, 500),
                        'device_name' => $device->device_name,
                        'last_used_at' => $now,
                    ];
                    if (SchemaGuard::hasColumn('personal_access_tokens', 'browser')) {
                        $tokenMetadata['browser'] = $device->browser;
                    }
                    if (SchemaGuard::hasColumn('personal_access_tokens', 'platform')) {
                        $tokenMetadata['platform'] = $device->platform;
                    }
                    if (SchemaGuard::hasColumn('personal_access_tokens', 'location') && ! empty($device->last_location)) {
                        $tokenMetadata['location'] = $device->last_location;
                    }

                    try {
                        DB::table('personal_access_tokens')
                            ->where('id', $pat->id)
                            ->update($tokenMetadata);
                    } catch (\Throwable) {
                        try {
                            DB::table('personal_access_tokens')
                                ->where('id', $pat->id)
                                ->update([
                                    'ip_address' => $ip,
                                    'user_agent' => substr($userAgent, 0, 500),
                                    'device_name' => $device->device_name,
                                    'last_used_at' => $now,
                                ]);
                        } catch (\Throwable) {
                            // Best effort
                        }
                    }
                }

                // 3. Create the single active session for this (user, device, client, auth_scope)
                $sessionAttributes = [
                    'user_id' => $user->id,
                    'api_client_id' => $client->id,
                    'tenant_id' => $tenantId,
                    'user_device_id' => $device->id,
                    'personal_access_token_id' => $pat?->id,
                    'device_uuid' => $device->uuid,
                    'device_name' => $device->device_name,
                    'login_ip' => $ip,
                    'ip_address' => $ip,
                    'user_agent' => $userAgent,
                    'browser' => $device->browser,
                    'platform' => $device->platform,
                    'location' => $device->last_location,
                    'permissions' => array_values($permissions),
                    'expires_at' => $now->copy()->addDays(30),
                    'last_seen_at' => $now,
                ];
                if (SchemaGuard::hasColumn('user_sessions', 'auth_scope')) {
                    $sessionAttributes['auth_scope'] = $normalizedScope;
                }
                if (SchemaGuard::hasColumn('user_sessions', 'active_slot_key')) {
                    $sessionAttributes['active_slot_key'] = $slotKey;
                }
                if (SchemaGuard::hasColumn('user_sessions', 'token_rotation_count')) {
                    $sessionAttributes['token_rotation_count'] = 0;
                }
                if (SchemaGuard::hasColumn('user_sessions', 'latitude')) {
                    $sessionAttributes['latitude'] = $device->latitude ?? null;
                }
                if (SchemaGuard::hasColumn('user_sessions', 'longitude')) {
                    $sessionAttributes['longitude'] = $device->longitude ?? null;
                }
                if (SchemaGuard::hasColumn('user_sessions', 'location_source')) {
                    $sessionAttributes['location_source'] = $device->location_source ?? null;
                }

                $userSession = UserSession::create($sessionAttributes);

                // 4. Record initial login IP in session_ip_histories
                if (SchemaGuard::hasTable('session_ip_histories')) {
                    SessionIpHistory::create([
                        'user_session_id' => $userSession->id,
                        'user_id' => $user->id,
                        'tenant_id' => $tenantId,
                        'previous_ip_address' => null,
                        'ip_address' => $ip,
                        'location' => $device->last_location,
                        'location_source' => $device->location_source ?? null,
                        'user_agent' => $userAgent,
                        'event_type' => 'login',
                        'observed_at' => $now,
                        'created_at' => $now,
                    ]);
                }

                $rootPair = RefreshToken::issueRoot($userSession);

                return [
                    'session' => $userSession,
                    'rootPair' => $rootPair,
                    'pat' => $pat,
                ];
            });

            // Blacklist superseded session UUIDs outside DB transaction
            foreach ($revokedSessionUuids as $oldUuid) {
                try {
                    $this->jwtService->revokeSessionUuid($oldUuid);
                } catch (\Throwable) {
                    // Best-effort cache revocation
                }
            }

            return $txResult;
        };

        $executeWithConcurrencyGuard = function () use ($createInTransaction): array {
            try {
                return $createInTransaction();
            } catch (UniqueConstraintViolationException $e) {
                // Retry once if a concurrent login raced on uq_us_active_slot_key
                return $createInTransaction();
            }
        };

        if ($slotKey !== null) {
            try {
                $txResult = Cache::lock('auth:session_slot:'.$slotKey, 5)->block(5, $executeWithConcurrencyGuard);
            } catch (\Throwable $e) {
                if ($e instanceof UniqueConstraintViolationException) {
                    throw $e;
                }
                // Fallback to DB row lock + unique index if cache lock store is unavailable
                $txResult = $executeWithConcurrencyGuard();
            }
        } else {
            $txResult = $executeWithConcurrencyGuard();
        }

        /** @var UserSession $userSession */
        $userSession = $txResult['session'];
        $rootPair = $txResult['rootPair'];
        $pat = $txResult['pat'];

        $jwtToken = $this->jwtService->generateTokenForUser($user, [
            'sid' => $userSession->uuid,
            'client_id' => $client->uuid,
            'tenant_id' => $userSession->tenant_id ?? $user->tenant_id,
            'amr' => $amr,
        ]);

        // If cross-OS separation occurred, issue a fresh device cookie bound to the separated device
        $cookieIdentifier = $resolved['identifier'];
        if ($device->identifier_hash !== hash('sha256', $cookieIdentifier)) {
            $cookieIdentifier = bin2hex(random_bytes(32));
            $device->update(['identifier_hash' => hash('sha256', $cookieIdentifier)]);
        }

        $cookie = $resolved['issue_cookie']
            ? $this->buildDeviceCookie($cookieIdentifier, $request)
            : null;

        return [
            'device' => $device,
            'session' => $userSession,
            'access_token' => $jwtToken,
            'refresh_token' => $rootPair['credential'],
            'pat' => $pat,
            'cookie' => $cookie,
            'refresh_cookie' => $this->buildRefreshTokenCookie($rootPair['credential'], $request),
        ];
    }

    /**
     * Revoke all active sessions and credentials belonging to a UserDevice.
     */
    public function revokeDevice(UserDevice $device, string $reason = 'device_logout'): int
    {
        $sessions = UserSession::where('user_device_id', $device->id)
            ->whereNull('revoked_at')
            ->get();

        $revoked = 0;
        foreach ($sessions as $session) {
            $session->revoke($reason);
            $revoked++;
        }

        return $revoked;
    }

    /**
     * Immediately revoke all active sessions, refresh tokens, and PATs belonging to a suspended tenant.
     * Platform super admins are excluded so they remain logged into the control plane.
     */
    public function revokeTenantSessions(int $tenantId, string $reason = 'tenant_suspended'): int
    {
        $tenantUserIds = DB::table('tenant_users')
            ->where('tenant_id', $tenantId)
            ->pluck('user_id')
            ->map(fn ($uid) => (int) $uid)
            ->unique()
            ->values()
            ->all();

        $sessions = UserSession::query()
            ->with('user')
            ->whereNull('revoked_at')
            ->where(function ($q) use ($tenantId, $tenantUserIds) {
                $q->where('tenant_id', $tenantId);
                if (! empty($tenantUserIds)) {
                    $q->orWhere(function ($sub) use ($tenantUserIds) {
                        $sub->whereNull('tenant_id')->whereIn('user_id', $tenantUserIds);
                    });
                }
            })
            ->get();

        $revoked = 0;
        foreach ($sessions as $session) {
            if ($session->user && UserAuthorizationService::hasPlatformSuperAdminRole($session->user)) {
                continue;
            }
            $session->revoke($reason);
            try {
                $this->jwtService->revokeSessionUuid($session->uuid);
            } catch (\Throwable) {
                // Best-effort cache revocation
            }
            $revoked++;
        }

        return $revoked;
    }

    /**
     * Build grouped device list for GET /api/v1/auth/sessions, preserving
     * backward-compatible flat fields for existing UI and tests while grouping
     * login sessions under each recognized device.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listDevicesWithSessions(User $user, ?UserSession $currentSession, ?int $currentPatId): array
    {
        $devices = UserDevice::where('user_id', $user->id)
            ->with(['sessions' => function ($q) {
                $q->orderByDesc('last_seen_at')->orderByDesc('id');
            }])
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->get();

        $items = [];
        $linkedPatIds = [];

        foreach ($devices as $device) {
            $allSessions = $device->sessions;
            foreach ($allSessions as $s) {
                if ($s->personal_access_token_id) {
                    $linkedPatIds[] = (int) $s->personal_access_token_id;
                }
            }

            $activeSessions = $allSessions->filter(fn (UserSession $s) => $s->isActive());
            if ($activeSessions->isEmpty()) {
                continue;
            }

            $isCurrentDevice = $currentSession !== null
                && (int) $currentSession->user_device_id === (int) $device->id;

            $formattedSessions = $activeSessions->map(function (UserSession $s) use ($currentSession) {
                $latestIp = $s->last_ip_address ?? $s->ip_address;

                return [
                    'id' => $s->uuid,
                    'uuid' => $s->uuid,
                    'login_ip' => $s->login_ip ?? $s->ip_address,
                    'ip_address' => $latestIp,
                    'last_ip_address' => $latestIp,
                    'is_current' => $currentSession !== null && (int) $currentSession->id === (int) $s->id,
                    'is_active' => true,
                    'status' => 'active',
                    'last_seen_at' => $s->last_seen_at?->toIso8601String(),
                    'created_at' => $s->created_at?->toIso8601String(),
                    'expires_at' => $s->expires_at?->toIso8601String(),
                    'revoked_at' => null,
                ];
            })->values()->all();

            $entry = [
                'id' => $device->uuid,
                'device_uuid' => $device->uuid,
                'user_id' => $user->id,
                'account_email' => $user->email,
                'name' => $device->device_name,
                'device_name' => $device->device_name,
                'device_type' => $device->device_type,
                'browser' => $device->browser ?? 'Web Browser',
                'platform' => $device->platform ?? 'Unknown OS',
                'ip_address' => $device->last_ip ?? '127.0.0.1',
                'last_ip' => $device->last_ip ?? '127.0.0.1',
                'last_ip_address' => $device->last_ip ?? '127.0.0.1',
                'user_agent' => $activeSessions->first()?->user_agent,
                'status' => 'Active',
                'is_current' => $isCurrentDevice,
                'is_active' => true,
                'active_sessions_count' => $activeSessions->count(),
                'last_used_at' => $device->last_seen_at?->toIso8601String()
                    ?? $device->created_at?->toIso8601String(),
                'last_seen_at' => $device->last_seen_at?->toIso8601String()
                    ?? $device->created_at?->toIso8601String(),
                'created_at' => $device->created_at?->toIso8601String(),
                'sessions' => $formattedSessions,
            ];

            if (! empty($device->last_location)) {
                $entry['location'] = $device->last_location;
            }

            $items[] = $entry;
        }

        // Legacy compatibility: orphan active UserSessions created without UserDevice
        $orphanSessions = UserSession::where('user_id', $user->id)
            ->whereNull('user_device_id')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->get();

        foreach ($orphanSessions as $orphan) {
            if ($orphan->personal_access_token_id) {
                $linkedPatIds[] = (int) $orphan->personal_access_token_id;
            }

            $isCurrent = $currentSession !== null && (int) $currentSession->id === (int) $orphan->id;
            $items[] = [
                'id' => $orphan->uuid,
                'device_uuid' => $orphan->device_uuid ?? $orphan->uuid,
                'name' => $orphan->device_name ?? 'Web Client',
                'device_name' => $orphan->device_name ?? 'Web Client',
                'device_type' => $this->inferDeviceType($orphan->user_agent, (string) ($orphan->device_name ?? '')),
                'browser' => $orphan->browser ?? $this->detector->parseBrowser($orphan->user_agent),
                'platform' => $orphan->platform ?? $this->detector->parsePlatform($orphan->user_agent),
                'ip_address' => $orphan->ip_address ?? '127.0.0.1',
                'last_ip' => $orphan->ip_address ?? '127.0.0.1',
                'user_agent' => $orphan->user_agent,
                'is_current' => $isCurrent,
                'is_active' => true,
                'active_sessions_count' => 1,
                'last_used_at' => ($orphan->last_seen_at ?? $orphan->created_at)?->toIso8601String(),
                'last_seen_at' => ($orphan->last_seen_at ?? $orphan->created_at)?->toIso8601String(),
                'created_at' => $orphan->created_at?->toIso8601String(),
                'sessions' => [[
                    'id' => $orphan->uuid,
                    'uuid' => $orphan->uuid,
                    'login_ip' => $orphan->login_ip ?? $orphan->ip_address,
                    'ip_address' => $orphan->ip_address,
                    'is_current' => $isCurrent,
                    'is_active' => true,
                    'status' => 'active',
                    'last_seen_at' => $orphan->last_seen_at?->toIso8601String(),
                    'created_at' => $orphan->created_at?->toIso8601String(),
                    'expires_at' => $orphan->expires_at?->toIso8601String(),
                    'revoked_at' => null,
                ]],
            ];
        }

        // Legacy compatibility: unlinked PersonalAccessTokens (e.g., LegacyTokenCompatibilityTest)
        $legacyTokensQuery = DB::table('personal_access_tokens')
            ->where('tokenable_id', $user->id)
            ->whereIn('tokenable_type', [get_class($user), 'App\Models\User', 'user']);

        if (! empty($linkedPatIds)) {
            $legacyTokensQuery->whereNotIn('id', $linkedPatIds);
        }

        $legacyTokens = $legacyTokensQuery->orderByDesc('last_used_at')->orderByDesc('id')->get();
        foreach ($legacyTokens as $token) {
            if (! empty($token->expires_at) && Carbon::parse($token->expires_at)->isPast()) {
                continue;
            }
            if (! empty($token->session_expires_at) && Carbon::parse($token->session_expires_at)->isPast()) {
                continue;
            }

            $browser = $token->browser ?? $this->detector->parseBrowser($token->user_agent);
            $platform = $token->platform ?? $this->detector->parsePlatform($token->user_agent);
            $deviceName = $token->device_name ?? $this->detector->parseDeviceName($token->user_agent);
            $isCurrent = $currentSession === null
                && $currentPatId !== null
                && (string) $token->id === (string) $currentPatId;

            $entry = [
                'id' => (string) $token->id,
                'user_id' => $user->id,
                'account_email' => $user->email,
                'name' => $token->name,
                'device_name' => $deviceName,
                'device_type' => $this->inferDeviceType($token->user_agent, (string) $deviceName),
                'browser' => $browser,
                'platform' => $platform,
                'ip_address' => $token->ip_address ?? '127.0.0.1',
                'last_ip' => $token->ip_address ?? '127.0.0.1',
                'last_ip_address' => $token->ip_address ?? '127.0.0.1',
                'user_agent' => $token->user_agent,
                'status' => 'Active',
                'is_current' => $isCurrent,
                'is_active' => true,
                'active_sessions_count' => 1,
                'last_used_at' => $token->last_used_at
                    ? Carbon::parse($token->last_used_at)->toIso8601String()
                    : ($token->created_at ? Carbon::parse($token->created_at)->toIso8601String() : null),
                'last_seen_at' => $token->last_used_at
                    ? Carbon::parse($token->last_used_at)->toIso8601String()
                    : ($token->created_at ? Carbon::parse($token->created_at)->toIso8601String() : null),
                'created_at' => $token->created_at
                    ? Carbon::parse($token->created_at)->toIso8601String()
                    : null,
                'sessions' => [],
            ];

            if (! empty($token->location)) {
                $entry['location'] = $token->location;
            }

            $items[] = $entry;
        }

        return $items;
    }
}
