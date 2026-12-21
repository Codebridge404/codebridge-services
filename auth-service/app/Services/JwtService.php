<?php

namespace App\Services;

use App\Models\Auth\RefreshToken;
use App\Models\Auth\User;
use App\Models\Auth\UserSession;
use Carbon\Carbon;
use Exception;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * [BD-0041] High-Performance Stateless JWT Token Issuer & Verifier.
 *
 * @ticket BD-0041
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Services/JwtService.php
 *
 * @date-time 2026-10-23T15:35:00+07:00
 *
 * Issues and verifies HMAC-SHA256 JWT tokens containing user claims and roles.
 */
class JwtService
{
    public const SUPPORT_AUDIENCE = 'codebridge-auth-support';

    protected string $secret;

    protected string $algo;

    protected int $ttl;

    protected int $refreshTtl;

    protected string $issuer;

    protected string $audience;

    public function __construct()
    {
        $this->secret = (string) config('jwt.secret');

        if (blank($this->secret) || strlen($this->secret) < 32) {
            throw new \RuntimeException(
                'JWT_SECRET must be configured and at least 32 characters.'
            );
        }

        $configuredAlgo = strtoupper(trim((string) config('jwt.algo', 'HS256')));
        $supportedAlgos = ['HS256', 'HS384', 'HS512', 'RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES512'];
        $this->algo = in_array($configuredAlgo, $supportedAlgos, true) ? $configuredAlgo : 'HS256';
        $this->ttl = max(1, (int) config('jwt.ttl', 15));
        $this->refreshTtl = (int) config('jwt.refresh_ttl', 43200);
        $this->issuer = (string) config('jwt.issuer', 'codebridge-auth-service');
        $this->audience = (string) config('jwt.audience', 'codebridge-api');
    }

    /**
     * Generate a signed JWT token for an authenticated user.
     */
    public function generateTokenForUser(User $user, array $extraClaims = []): string
    {
        $now = time();
        $exp = $now + ($this->ttl * 60);

        // Fetch user permissions if method exists
        $permissions = [];
        if (method_exists($user, 'getAllPermissions')) {
            $permissions = $user->getAllPermissions()->pluck('name')->toArray();
        }

        $payload = array_merge([
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'sub' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'token_use' => 'access',
            'tenant_id' => $user->tenant_id,
            'outlet_id' => $user->outlet_id,
            'department_id' => $user->department_id ?? null,
            'permissions' => $permissions,
            'session_version' => (int) $this->getSessionVersion($user->id),
            'tv' => max(1, (int) ($user->token_version ?? 1)),
            'iat' => $now,
            'nbf' => $now,
            'exp' => $exp,
            'jti' => (string) Str::uuid(),
        ], $extraClaims);

        return JWT::encode($payload, $this->secret, $this->algo);
    }

    /**
     * Decode and verify a JWT token.
     */
    public function decode(string $token): ?object
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret, $this->algo));

            if (empty($decoded->iss) || ! is_string($decoded->iss) || $decoded->iss !== $this->issuer) {
                Log::warning('Auth JWT decode rejected: missing or untrusted issuer.');

                return null;
            }

            $aud = $decoded->aud ?? null;
            $audienceMatches = is_string($aud)
                ? $aud === $this->audience
                : (is_array($aud) && in_array($this->audience, $aud, true));

            if (! empty($decoded->impersonation)) {
                $audienceMatches = $aud === self::SUPPORT_AUDIENCE && ! empty($decoded->sid);
            }
            if (! $audienceMatches) {
                Log::warning('Auth JWT decode rejected: missing or mismatched audience.');

                return null;
            }

            return $decoded;
        } catch (Exception $e) {
            Log::debug('JWT decode failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Verify a JWT token and return its payload as an associative array.
     */
    public function verify(string $token): ?array
    {
        $decoded = $this->decode($token);

        return $decoded ? (array) $decoded : null;
    }

    /**
     * Resolve the cross-service shared Redis revocation store when enabled.
     */
    protected function sharedRevocationCache(): ?Repository
    {
        if (! config('cache.stores.revocation.enabled', false) && config('cache.default') !== 'redis') {
            return null;
        }

        try {
            return Cache::store('revocation');
        } catch (\Throwable) {
            return null;
        }
    }

    protected function getSessionVersion(int|string $userId): int
    {
        $local = (int) Cache::get('session_version:'.$userId, 0);
        $shared = $this->sharedRevocationCache();
        if ($shared) {
            try {
                $remote = (int) $shared->get('session_version:'.$userId, 0);

                return max($local, $remote);
            } catch (\Throwable) {
                // ignore Redis fallback error
            }
        }

        return $local;
    }

    /**
     * Mark a JWT token as revoked by its unique JTI.
     */
    public function revokeToken(string $jti, ?int $ttl = null): void
    {
        $seconds = $ttl ?? $this->getTtlSeconds();
        Cache::put("revoked_jwt:{$jti}", true, $seconds);
        if ($shared = $this->sharedRevocationCache()) {
            try {
                $shared->put("revoked_jwt:{$jti}", true, $seconds);
            } catch (\Throwable) {
                // Safeguard
            }
        }
    }

    /**
     * Check if a JWT token JTI has been revoked.
     */
    public function isRevoked(string $jti): bool
    {
        if ((bool) Cache::get("revoked_jwt:{$jti}", false)) {
            return true;
        }

        if ($shared = $this->sharedRevocationCache()) {
            try {
                return (bool) $shared->get("revoked_jwt:{$jti}", false);
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    /**
     * Mark a specific session UUID (sid) as revoked across services.
     */
    public function revokeSessionUuid(string $sid, ?int $ttl = null): void
    {
        if (trim($sid) === '') {
            return;
        }

        $seconds = $ttl ?? ($this->getTtlSeconds() + 60);
        Cache::put("revoked_sid:{$sid}", true, $seconds);
        if ($shared = $this->sharedRevocationCache()) {
            try {
                $shared->put("revoked_sid:{$sid}", true, $seconds);
            } catch (\Throwable) {
                // Safeguard
            }
        }
    }

    /**
     * Check whether a session UUID (sid) has been revoked.
     */
    public function isSessionUuidRevoked(string $sid): bool
    {
        if (trim($sid) === '') {
            return false;
        }

        if ((bool) Cache::get("revoked_sid:{$sid}", false)) {
            return true;
        }

        if ($shared = $this->sharedRevocationCache()) {
            try {
                return (bool) $shared->get("revoked_sid:{$sid}", false);
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    /**
     * Mark all tokens issued to a user prior to now as revoked.
     */
    public function revokeAllUserTokens(int|string $userId, ?int $ttl = null): void
    {
        $seconds = $ttl ?? ($this->refreshTtl * 60);
        $version = $this->getSessionVersion($userId);
        $nextVersion = $version + 1;
        $now = time();

        Cache::put("session_version:{$userId}", $nextVersion, $seconds);
        Cache::put("revoked_user_sessions:{$userId}", $now, $seconds);

        if ($shared = $this->sharedRevocationCache()) {
            try {
                $shared->put("session_version:{$userId}", $nextVersion, $seconds);
                $shared->put("revoked_user_sessions:{$userId}", $now, $seconds);
            } catch (\Throwable) {
                // Safeguard
            }
        }
    }

    /**
     * Check if a user's tokens issued before a specific timestamp are revoked.
     */
    public function isUserSessionRevoked(int|string $userId, int $tokenIssuedAt, ?int $version = null): bool
    {
        if ($version !== null) {
            return $version !== $this->getSessionVersion($userId);
        }

        $revokedAt = Cache::get("revoked_user_sessions:{$userId}");
        if ($revokedAt !== null && $tokenIssuedAt <= (int) $revokedAt) {
            return true;
        }

        if ($shared = $this->sharedRevocationCache()) {
            try {
                $sharedRevokedAt = $shared->get("revoked_user_sessions:{$userId}");
                if ($sharedRevokedAt !== null && $tokenIssuedAt <= (int) $sharedRevokedAt) {
                    return true;
                }
            } catch (\Throwable) {
                // ignore
            }
        }

        return false;
    }

    /**
     * Generate a signed refresh JWT token for an authenticated user.
     */
    public function generateRefreshTokenForUser(User $user, array $extraClaims = []): string
    {
        $now = time();
        $exp = $now + $this->getRefreshTtlSeconds();

        $payload = array_merge([
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'sub' => (string) $user->id,
            'token_use' => 'refresh',
            'session_version' => $this->getSessionVersion($user->id),
            'iat' => $now,
            'nbf' => $now,
            'exp' => $exp,
            'jti' => (string) Str::uuid(),
        ], $extraClaims);

        return JWT::encode($payload, $this->secret, $this->algo);
    }

    /**
     * Verify a refresh JWT token and ensure it has token_use=refresh and is not revoked.
     */
    public function verifyRefreshToken(string $token): ?array
    {
        $token = trim($token);

        // Rotating Opaque Refresh Token (rt_<token_id>_<secret>) support
        if (str_starts_with($token, 'rt_')) {
            $parsed = RefreshToken::parseCredential($token);
            if (! $parsed) {
                return null;
            }

            $refreshToken = RefreshToken::where('token_id', $parsed['token_id'])->first();
            if (! $refreshToken || ! $refreshToken->isValid()) {
                return null;
            }

            $incomingHash = hash('sha256', $token);
            if (! hash_equals($refreshToken->token_hash, $incomingHash)) {
                return null;
            }

            $session = $refreshToken->session;
            if (! $session || ! $session->isActive()) {
                return null;
            }

            return [
                'sub' => (string) $session->user_id,
                'sid' => (string) $session->uuid,
                'token_use' => 'refresh',
                'client_id' => $session->client?->uuid,
                'is_rotating_token' => true,
                'token_id' => $refreshToken->token_id,
                'iat' => $refreshToken->created_at?->timestamp ?? time(),
                'exp' => $refreshToken->expires_at->timestamp,
                'jti' => $refreshToken->token_id,
            ];
        }

        $payload = $this->verify($token);
        if (! $payload) {
            return null;
        }

        if (! empty($payload['sid'])) {
            $session = $this->sessionForPayload($payload);
            if (! $session) {
                return null;
            }

            // Enforce account inactivity timeout on token refresh
            if (! empty($payload['sub'])) {
                $user = User::find($payload['sub']);
                if ($user) {
                    $inactivityDays = $user->session_inactivity_days ?: 180;
                    $lastActive = $session->last_used_at ? \Illuminate\Support\Carbon::parse($session->last_used_at) : ($session->created_at ? \Illuminate\Support\Carbon::parse($session->created_at) : null);
                    if ($lastActive && $lastActive->copy()->addDays($inactivityDays)->isPast()) {
                        $session->delete();

                        return null;
                    }
                    $session->forceFill(['last_used_at' => now()])->save();
                }
            }
        }

        // Must be explicitly marked as a refresh token
        if (($payload['token_use'] ?? null) !== 'refresh') {
            return null;
        }

        // Check revocation
        if (isset($payload['jti']) && $this->isRevoked($payload['jti'])) {
            return null;
        }

        // Check if user's global sessions were invalidated
        $iat = $payload['iat'] ?? 0;
        if (isset($payload['sub']) && $this->isUserSessionRevoked($payload['sub'], (int) $iat, $payload['session_version'] ?? null)) {
            return null;
        }

        return $payload;
    }

    public function bindSession($token): void
    {
        try {
            $token->forceFill(['session_expires_at' => now()->addSeconds($this->getRefreshTtlSeconds())])->save();
        } catch (\Throwable $e) {
            Log::warning('bindSession: failed to update session_expires_at: '.$e->getMessage());
        }
    }

    public function sessionForPayload(array $payload)
    {
        if (empty($payload['sid'])) {
            return null;
        }

        $sid = (string) $payload['sid'];

        // 1. Resolve enterprise UserSession if sid is a UUID
        if (Str::isUuid($sid)) {
            try {
                $userSession = UserSession::where('uuid', $sid)->first();
                if (! $userSession || ! $userSession->isActive()) {
                    return null;
                }
                if (! empty($payload['sub']) && (string) $userSession->user_id !== (string) $payload['sub']) {
                    return null;
                }

                return $userSession;
            } catch (\Throwable $e) {
                Log::warning('sessionForPayload UserSession lookup error: '.$e->getMessage());

                return null;
            }
        }

        // 2. Legacy fallback: resolve Sanctum PersonalAccessToken (supporting both new and legacy tokenable_type)
        try {
            $session = PersonalAccessToken::where('id', $sid)
                ->where('tokenable_id', $payload['sub'])
                ->whereIn('tokenable_type', [User::class, 'App\Models\User', 'user'])
                ->first();

            if (! $session) {
                return null;
            }

            // Check custom session expiration if column is present on model
            if (! empty($session->session_expires_at) && Carbon::parse($session->session_expires_at)->isPast()) {
                return null;
            }

            // Check standard Sanctum token expiration if present
            if (! empty($session->expires_at) && Carbon::parse($session->expires_at)->isPast()) {
                return null;
            }

            return $session;
        } catch (\Throwable $e) {
            Log::warning('sessionForPayload lookup error: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Get TTL in seconds.
     */
    public function getTtlSeconds(): int
    {
        return $this->ttl * 60;
    }

    /**
     * Get Refresh TTL in seconds.
     */
    public function getRefreshTtlSeconds(): int
    {
        return $this->refreshTtl * 60;
    }
}
