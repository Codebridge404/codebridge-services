<?php

/**
 * Author: Antigravity Team
 * Date: 2026-11-05
 * Task: BD-0139
 */

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\AcceptInviteRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\QuickSwitchRequest;
use App\Http\Requests\Auth\RefreshTokenRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\SendVerificationLinkRequest;
use App\Http\Requests\Auth\UpdatePasswordRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Requests\Auth\UploadProfileImageRequest;
use App\Http\Resources\User\UserResource;
use App\Http\Responses\HttpStatus;
use App\Http\Responses\ResponseCode;
use App\Models\Auth\RefreshToken;
use App\Models\Auth\User;
use App\Models\Auth\UserDevice;
use App\Models\Auth\UserPosPin;
use App\Models\Auth\UserSession;
use App\Models\Organization\Outlet;
use App\Models\Organization\Tenant;
use App\Models\Organization\TenantUser;
use App\Models\Organization\TenantUserOutlet;
use App\Models\Security\ApiClient;
use App\Models\Security\SecurityEvent;
use App\Services\ClientIpResolver;
use App\Services\DeviceDetectorService;
use App\Services\DeviceSessionService;
use App\Services\ImageService;
use App\Services\JwtService;
use App\Services\ModuleEntitlementService;
use App\Services\PinService;
use App\Services\SharedSecurityStateService;
use App\Services\TwoFactorService;
use App\Services\UserAuthorizationService;
use App\Support\SchemaGuard;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * [BD-0001] Central Authentication, Multi-Tenant Session & Security Controller.
 *
 * @ticket BD-0001
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/AuthController.php
 *
 * @related-model App\Models\Auth\User, App\Models\Organization\TenantUser, App\Models\Auth\UserPosPin
 *
 * Process Capabilities:
 * 1. Sanitizes login input against null-byte injection and multi-identifier login (email or phone).
 * 2. High-performance Redis/Cache account lockout protection (5 failed attempts = 15-minute lock).
 * 3. BCrypt / Argon2 password verification with automated counter reset.
 * 4. Dual-token issuance: Stateless Enterprise JWT (15m access token) + Rotating Refresh Token (30d).
 * 5. POS Cashier Quick-Switch powered by SHA-256 hashed user_pos_pins.
 * 6. Multi-tenant workspace and outlet context resolution for Elements OpenAPI docs.
 */
class AuthController extends Controller
{
    /**
     * Central Authentication supporting Email and Phone Number Login.
     * POST /api/v1/auth/login
     */
    #[OpenApiResponse(status: 200, description: 'Login successful', type: 'array{status: string, message: string, access_token: string, refresh_token: string, token_type: string, expires_in: int, user: \App\Http\Resources\User\UserResource}')]
    #[OpenApiResponse(status: 403, description: 'Two-factor authentication required', type: 'array{status: string, code: string, message: string, status_mfa?: string, two_factor_required?: bool, challenge_token?: string, expires_in?: int}')]
    public function login(LoginRequest $request)
    {
        $rawEmail = $request->input('email');
        $rawPhone = $request->input('phone');
        $rawLogin = $request->input('login') ?? $request->input('identifier');

        foreach (['email' => $rawEmail, 'phone' => $rawPhone, 'login' => $rawLogin] as $field => $val) {
            if ($val !== null && preg_match('/[\x00-\x1F\x7F]/', (string) $val)) {
                throw ValidationException::withMessages([
                    $field => ['The login identifier contains invalid characters.'],
                ]);
            }
        }

        $email = $rawEmail ? trim((string) $rawEmail) : null;
        $phone = $rawPhone ? trim((string) $rawPhone) : null;
        $login = $rawLogin ? trim((string) $rawLogin) : null;

        if (! $email && ! $phone && ! $login) {
            throw ValidationException::withMessages([
                'email' => ['Please provide an email address or phone number to sign in.'],
            ]);
        }

        // Global IP Rate Limiting (30 requests/minute per IP)
        $ipKey = 'auth:login:ip:'.hash('sha256', (string) $request->ip());
        $ipAttempts = RateLimiter::increment($ipKey, 60);
        if ($ipAttempts > 30) {
            return $this->tooManyAttemptsResponse(
                seconds: RateLimiter::availableIn($ipKey),
                code: 'TOO_MANY_ATTEMPTS'
            );
        }

        // Query user by email OR phone number flexibly
        $query = User::query();

        if ($email && $phone) {
            $query->where(function ($q) use ($email, $phone) {
                $q->where('email', $email)
                    ->orWhere('phone', $phone)
                    ->orWhere('email', $phone)
                    ->orWhere('phone', $email);
            });
        } elseif ($email) {
            $query->where(function ($q) use ($email) {
                $q->where('email', $email)->orWhere('phone', $email);
            });
        } elseif ($phone) {
            $query->where(function ($q) use ($phone) {
                $q->where('phone', $phone)->orWhere('email', $phone);
            });
        } elseif ($login) {
            $query->where(function ($q) use ($login) {
                $q->where('email', $login)->orWhere('phone', $login);
            });
        }

        $user = $query->first();

        // Block deactivated accounts
        if ($user && isset($user->is_active) && ! (bool) $user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['This account is inactive. Please contact your administrator.'],
            ]);
        }

        // Determine lockout tracking subject (user ID or hashed identifier)
        $primaryIdentifier = $email ?? $phone ?? $login;
        $subject = $user ? (string) $user->id
            : 'unknown:'.hash('sha256', mb_strtolower($primaryIdentifier));

        $failedKey = 'auth:failed_attempts:'.$subject;
        $lockedKey = 'auth:login_lockout:'.$subject;
        $expiresKey = 'auth:login_lockout_expire:'.$subject;

        // Check if account is locked out
        if (Cache::get($lockedKey, false) || ($user && $user->isLockedOut())) {
            $lockoutExpire = (int) Cache::get($expiresKey, now()->addMinutes(15)->timestamp);
            $remainingSeconds = max(1, $lockoutExpire - now()->timestamp);

            return $this->tooManyAttemptsResponse(
                seconds: $remainingSeconds,
                code: 'ACCOUNT_LOCKED_OUT',
            );
        }

        // Verify password
        if (! $user || ! Hash::check($request->password, $user->password)) {
            $attempts = (int) Cache::increment($failedKey);
            Cache::put($failedKey, $attempts, now()->addMinutes(30));

            if ($attempts >= 5) {
                $expire = now()->addMinutes(15);
                Cache::put($lockedKey, true, $expire);
                Cache::put($expiresKey, $expire->timestamp, $expire);
                Cache::forget($failedKey);

                Log::warning('User account locked out due to multiple failed login attempts', [
                    'subject' => $subject,
                    'email' => $user?->email ?? $email,
                    'phone' => $user?->phone ?? $phone,
                    'ip' => $request->ip(),
                ]);
            }

            throw ValidationException::withMessages([
                'email' => ['The provided credentials (email or phone number) are incorrect.'],
            ]);
        }

        // Reset failed attempt counters on successful authentication
        Cache::forget($failedKey);
        Cache::forget($lockedKey);
        Cache::forget($expiresKey);

        // Block login when user's organization is suspended (platform super admins exempt; multi-org users fall back to an active org)
        if ($user->tenant_id && ! UserAuthorizationService::hasPlatformSuperAdminRole($user)) {
            if (SharedSecurityStateService::isTenantSuspended((int) $user->tenant_id)) {
                $alternateActiveTenantId = DB::table('tenant_users as tu')
                    ->join('tenants as t', 't.id', '=', 'tu.tenant_id')
                    ->where('tu.user_id', $user->id)
                    ->where('tu.status', 'active')
                    ->whereNotIn('t.status', ['suspended', 'disabled', 'deleted'])
                    ->value('t.id');

                if ($alternateActiveTenantId) {
                    $user->requestTenantId = (int) $alternateActiveTenantId;
                    $user->pendingTenantId = (int) $alternateActiveTenantId;
                    $user->unsetRelation('roles');
                } else {
                    return $this->forbiddenResponse(
                        message: 'Your organization account is currently suspended. Please contact your administrator.',
                        errorCode: 'TENANT_SUSPENDED'
                    );
                }
            }
        }

        // MFA verification check
        if ((bool) ($user->two_factor_enabled ?? false)) {
            /** @var TwoFactorService $twoFactorService */
            $twoFactorService = app(TwoFactorService::class);
            $challengeToken = $twoFactorService->createChallengeToken($user);

            return $this->forbiddenResponse(
                message: 'Two-factor authentication is required.',
                errorCode: ResponseCode::TWO_FACTOR_REQUIRED,
                headers: [
                    'Cache-Control' => 'no-store',
                    'Pragma' => 'no-cache',
                ],
                extra: [
                    'status' => 'requires_mfa',
                    'requires_two_factor' => true,
                    'two_factor_required' => true,
                    'challenge_id' => $challengeToken,
                    'challenge_token' => $challengeToken,
                    'expires_in' => 300,
                ]
            );
        }

        // Resolve ApiClient (prioritize middleware-injected client)
        $client = $request->attributes->get('api_client');
        if (! $client) {
            $clientKey = $request->header('X-Client-Key') ?? $request->header('X-App-Key') ?? $request->input('client_key');
            if ($clientKey) {
                $client = ApiClient::where('client_key', $clientKey)->active()->first();
            }
            if (! $client) {
                $client = ApiClient::where('client_key', 'client_web_admin_cb2026')->first() ?? ApiClient::first();
            }
            if (! $client) {
                $client = ApiClient::create([
                    'name' => 'Default Platform Client',
                    'client_key' => 'client_web_admin_cb2026',
                    'client_type' => 'first_party',
                    'is_active' => true,
                ]);
            }
        }

        // Resolve verified tenant membership
        $sessionTenantId = null;
        if ($user->tenant_id) {
            $hasMembership = DB::table('tenant_users')
                ->where('tenant_id', $user->tenant_id)
                ->where('user_id', $user->id)
                ->exists();
            if ($hasMembership || UserAuthorizationService::hasPlatformSuperAdminRole($user)) {
                $sessionTenantId = $user->tenant_id;
            }
        }

        $sessionPermissions = method_exists($user, 'getAllPermissions')
            ? $user->getAllPermissions()->pluck('name')->values()->toArray()
            : [];

        /** @var DeviceSessionService $deviceSessionService */
        $deviceSessionService = app(DeviceSessionService::class);
        $sessionBundle = $deviceSessionService->createAuthenticatedSession(
            user: $user,
            client: $client,
            request: $request,
            tenantId: $sessionTenantId,
            permissions: $sessionPermissions,
            amr: ['pwd'],
            createPat: true
        );

        $userSession = $sessionBundle['session'];
        $jwtToken = $sessionBundle['access_token'];
        $refreshToken = $sessionBundle['refresh_token'];
        $deviceCookie = $sessionBundle['cookie'];

        /** @var JwtService $jwtService */
        $jwtService = app(JwtService::class);

        // Resolve workspace branding
        if ($user->tenant_id) {
            $tenant = DB::table('tenants')->where('id', $user->tenant_id)->first();
            if ($tenant) {
                $user->tenant_name = $tenant->name;
                $user->company_name = $tenant->name;
                $user->tenant_logo_url = $tenant->logo_url ?? null;
                $user->logo_url = $tenant->logo_url ?? null;
            }
        }

        Auth::setUser($user);
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_tenant_id', $user->tenant_id);

        $this->recordAuditLog(
            action: 'auth.login',
            module: 'auth',
            entityType: 'user',
            entityId: (string) $user->id,
            details: "User {$user->email} logged in successfully",
            userId: $user->id,
            userName: $user->name,
            tenantId: $user->tenant_id
        );

        $response = $this->successResponse(
            message: 'Login successful.',
            headers: [
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
            ],
            extra: [
                'access_token' => $jwtToken,
                'refresh_token' => $refreshToken,
                'session_id' => $userSession->uuid,
                'session_uuid' => $userSession->uuid,
                'device_id' => $sessionBundle['device']->uuid,
                'token_type' => 'Bearer',
                'expires_in' => $jwtService->getTtlSeconds(),
                'csrf_token' => $request->hasSession() ? $request->session()->token() : null,
                'user' => new UserResource($user),
            ]
        );

        if ($deviceCookie) {
            $response->withCookie($deviceCookie);
        }
        $response->withCookie($this->buildRefreshTokenCookie($request, $refreshToken));

        return $response;
    }

    /**
     * Build an HttpOnly refresh token cookie (__Host-cb_refresh over HTTPS, cb_refresh on local HTTP).
     */
    protected function buildRefreshTokenCookie(Request $request, string $refreshToken): Cookie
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
     * Expire both HTTPS (__Host-cb_refresh) and local HTTP (cb_refresh) HttpOnly refresh cookies.
     *
     * @return array<int, Cookie>
     */
    protected function forgetRefreshTokenCookies(Request $request): array
    {
        $secure = $request->isSecure() || (bool) config('session.secure', false);

        return [
            cookie('__Host-cb_refresh', '', -60, '/', null, true, true, false, 'lax'),
            cookie('cb_refresh', '', -60, '/', null, $secure, true, false, 'lax'),
        ];
    }

    /**
     * Cashier Fast PIN Quick-Switch (Physical Register Quick-Switch).
     * POST /api/v1/auth/quick-switch
     */
    #[OpenApiResponse(status: 200, description: 'Cashier quick-switch successful', type: 'array{status: string, message: string, access_token: string, refresh_token: string, token_type: string, expires_in: int, user: \App\Http\Resources\User\UserResource}')]
    public function quickSwitch(QuickSwitchRequest $request)
    {
        $pin = trim($request->pin_code);

        // Derive tenant context server-side or validate explicit parameter
        $tenantId = $request->user()?->tenant_id ?? ($request->filled('tenant_id') ? (int) $request->tenant_id : null);
        if (! $tenantId) {
            return $this->errorResponse(
                'Tenant context is required for fast cashier PIN switch.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::TENANT_REQUIRED
            );
        }

        // Strict rate limiting on fast PIN verification
        $ipThrottleKey = 'auth:quick_switch:ip:'.hash('sha256', (string) ($request->ip().'|'.$tenantId));
        if (RateLimiter::tooManyAttempts($ipThrottleKey, 10)) {
            return $this->tooManyAttemptsResponse(RateLimiter::availableIn($ipThrottleKey), 'TOO_MANY_ATTEMPTS');
        }

        // Search active PINs strictly scoped to this tenant
        $posPinQuery = UserPosPin::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['user', 'tenant']);

        if ($request->filled('user_id')) {
            $posPinQuery->where('user_id', $request->user_id);
        }

        $candidatePins = $posPinQuery->get();
        $matchedPin = null;
        $matchedCount = 0;

        foreach ($candidatePins as $posPin) {
            if ($posPin->isLockedOut()) {
                continue;
            }

            $isBcrypt = str_starts_with($posPin->pin_hash, '$2') || str_starts_with($posPin->pin_hash, '$argon2');
            $matches = false;
            if ($isBcrypt) {
                $matches = Hash::check($pin, $posPin->pin_hash);
            } else {
                $matches = PinService::matches($pin, $posPin->pin_hash);
                if ($matches) {
                    // Transparently upgrade legacy hash to bcrypt
                    $posPin->update(['pin_hash' => Hash::make($pin)]);
                }
            }

            if ($matches) {
                $matchedPin = $posPin;
                $matchedCount++;
            }
        }

        // Fail-closed on ambiguous PIN matches across different cashiers in same tenant
        if ($matchedCount > 1) {
            return $this->errorResponse(
                'Multiple cashiers share this PIN. Please provide user_id to specify your account.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::AMBIGUOUS_PIN
            );
        }

        if (! $matchedPin) {
            RateLimiter::hit($ipThrottleKey, 600);

            return $this->errorResponse(
                'Invalid staff PIN code. Please check and try again.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::INVALID_PIN
            );
        }

        RateLimiter::clear($ipThrottleKey);
        $matchedPin->update(['last_used_at' => now(), 'failed_attempts' => 0]);

        $user = $matchedPin->user;

        if (! $user || ! (bool) $user->is_active) {
            return $this->errorResponse(
                'Cashier account is deactivated or inactive.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::ACCOUNT_INACTIVE
            );
        }

        if ($user->isLockedOut() || Cache::get('auth:login_lockout:'.$user->id, false)) {
            $lockoutExpire = (int) Cache::get('auth:login_lockout_expire:'.$user->id, now()->addMinutes(15)->timestamp);
            $remaining = max(1, $lockoutExpire - now()->timestamp);

            return $this->tooManyAttemptsResponse(
                seconds: $remaining,
                code: 'ACCOUNT_LOCKED_OUT',
            );
        }

        /** @var JwtService $jwtService */
        $jwtService = app(JwtService::class);
        /** @var DeviceDetectorService $detector */
        $detector = app(DeviceDetectorService::class);
        $deviceId = $request->header('X-Device-Id') ?? $request->input('device_id') ?? $request->input('device_uuid');
        $deviceName = $request->device_name ?? ($deviceId ? "Trusted POS Terminal ({$deviceId})" : 'POS Register Terminal ('.$detector->parseDeviceName($request->userAgent()).')');
        $browser = $detector->parseBrowser($request->userAgent());
        $platform = $detector->parsePlatform($request->userAgent());
        $location = $detector->parseLocation($request);
        $expiresAt = now()->addSeconds($jwtService->getRefreshTtlSeconds());

        // Enforce Principle of Least Privilege: POS PIN login grants limited POS abilities only
        $posAbilities = ['pos:access', 'pos:sales', 'pos:orders', 'pos:cashier'];
        $tokenResult = $user->createToken($deviceName, $posAbilities, $expiresAt);
        $plainToken = $tokenResult->plainTextToken;

        $posTokenMetadata = [
            'ip_address' => $request->ip(),
            'user_agent' => substr($request->userAgent() ?? '', 0, 500),
            'device_name' => $deviceName,
            'last_used_at' => now(),
        ];
        if (SchemaGuard::hasColumn('personal_access_tokens', 'browser')) {
            $posTokenMetadata['browser'] = $browser;
        }
        if (SchemaGuard::hasColumn('personal_access_tokens', 'platform')) {
            $posTokenMetadata['platform'] = $platform;
        }
        if (SchemaGuard::hasColumn('personal_access_tokens', 'location') && ! empty($location)) {
            $posTokenMetadata['location'] = $location;
        }

        try {
            DB::table('personal_access_tokens')
                ->where('id', $tokenResult->accessToken->id)
                ->update($posTokenMetadata);
        } catch (\Throwable $e) {
            try {
                DB::table('personal_access_tokens')
                    ->where('id', $tokenResult->accessToken->id)
                    ->update([
                        'ip_address' => $request->ip(),
                        'user_agent' => substr($request->userAgent() ?? '', 0, 500),
                        'device_name' => $deviceName,
                        'last_used_at' => now(),
                    ]);
            } catch (\Throwable $ignored) {
            }
        }

        if ($user->tenant_id) {
            $tenant = DB::table('tenants')->where('id', $user->tenant_id)->first();
            if ($tenant) {
                $user->tenant_name = $tenant->name;
                $user->company_name = $tenant->name;
                $user->tenant_logo_url = $tenant->logo_url ?? null;
                $user->logo_url = $tenant->logo_url ?? null;
            }
        }

        /** @var JwtService $jwtService */
        $jwtService = app(JwtService::class);
        $jwtService->bindSession($tokenResult->accessToken);
        $posClaims = [
            'sid' => (string) $tokenResult->accessToken->id,
            'scope' => 'pos',
            'is_pos_session' => true,
            'trusted_device_id' => $deviceId,
            'permissions' => $posAbilities,
        ];
        $jwtToken = $jwtService->generateTokenForUser($user, $posClaims);
        $refreshToken = $jwtService->generateRefreshTokenForUser($user, $posClaims);

        Auth::setUser($user);
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_tenant_id', $user->tenant_id);

        $this->recordAuditLog(
            action: 'auth.quick_switch',
            module: 'auth',
            entityType: 'user',
            entityId: (string) $user->id,
            details: "Cashier {$user->name} performed fast PIN quick-switch",
            userId: $user->id,
            userName: $user->name,
            tenantId: $tenantId
        );

        return $this->successResponse(
            message: "Welcome back, {$user->name}!",
            extra: [
                'access_token' => $jwtToken,
                'refresh_token' => $refreshToken,
                'token_type' => 'Bearer',
                'expires_in' => $jwtService->getTtlSeconds(),
                'csrf_token' => $request->hasSession() ? $request->session()->token() : null,
                'user' => new UserResource($user),
            ]
        );
    }

    /**
     * Refresh Access Token using Refresh Token.
     * POST /api/v1/auth/refresh
     */
    #[OpenApiResponse(status: 200, description: 'Tokens refreshed successfully', type: 'array{status: string, message: string, access_token: string, refresh_token: string, token_type: string, expires_in: int, user: \App\Http\Resources\User\UserResource}')]
    #[OpenApiResponse(status: 401, description: 'Invalid or expired refresh token', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 403, description: 'Account inactive or locked out', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 404, description: 'User not found', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Refresh token required', type: 'array{status: string, code: string, message: string}')]
    public function refresh(RefreshTokenRequest $request)
    {
        $refreshToken = $request->cookie('__Host-cb_refresh')
            ?? $request->cookie('cb_refresh')
            ?? $request->input('refresh_token')
            ?? $request->bearerToken();

        if (! $refreshToken) {
            return $this->errorResponse(
                'Refresh token is required.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::TOKEN_REQUIRED
            );
        }

        // 1. Rotating Opaque Refresh Token Flow (rt_<token_id>_<secret>)
        if (str_starts_with(trim($refreshToken), 'rt_')) {
            try {
                $rotated = RefreshToken::rotate($refreshToken);
            } catch (\InvalidArgumentException $e) {
                $res = $this->errorResponse(
                    $e->getMessage(),
                    HttpStatus::UNPROCESSABLE_ENTITY,
                    ResponseCode::INVALID_REFRESH_TOKEN
                );
                foreach ($this->forgetRefreshTokenCookies($request) as $c) {
                    $res->withCookie($c);
                }

                return $res;
            } catch (\RuntimeException $e) {
                $res = $this->unauthorizedResponse(
                    $e->getMessage(),
                    ResponseCode::INVALID_REFRESH_TOKEN
                );
                foreach ($this->forgetRefreshTokenCookies($request) as $c) {
                    $res->withCookie($c);
                }

                return $res;
            }

            $session = $rotated['session'];
            $session->touchLastSeen(ClientIpResolver::resolve($request), $request->userAgent(), force: true, request: $request, eventType: 'refresh');
            $user = $session->user;

            if (! $user) {
                return $this->notFoundResponse(
                    'User associated with this token was not found.',
                    ResponseCode::USER_NOT_FOUND
                );
            }

            if (isset($user->is_active) && ! (bool) $user->is_active) {
                return $this->forbiddenResponse(
                    'User account is deactivated.',
                    ResponseCode::ACCOUNT_INACTIVE
                );
            }

            if ($user->isLockedOut()) {
                $lockoutExpire = (int) Cache::get('auth:login_lockout_expire:'.$user->id, now()->addMinutes(15)->timestamp);
                $remaining = max(1, $lockoutExpire - now()->timestamp);

                return $this->errorResponse(
                    "Account is temporarily locked out. Please try again in {$remaining} seconds.",
                    HttpStatus::LOCKED,
                    ResponseCode::ACCOUNT_LOCKED_OUT
                );
            }

            $activeTenantId = $session->tenant_id
                ? (int) $session->tenant_id
                : ($user->tenant_id ? (int) $user->tenant_id : null);

            if ($activeTenantId
                && ! UserAuthorizationService::hasPlatformSuperAdminRole($user)
                && SharedSecurityStateService::isTenantSuspended($activeTenantId)
            ) {
                $session->revoke('tenant_suspended');
                $res = $this->forbiddenResponse(
                    'Your organization account is currently suspended.',
                    'TENANT_SUSPENDED'
                );
                foreach ($this->forgetRefreshTokenCookies($request) as $c) {
                    $res->withCookie($c);
                }

                return $res;
            }

            if ($activeTenantId) {
                $user->requestTenantId = $activeTenantId;
                $user->pendingTenantId = $activeTenantId;
                $user->unsetRelation('roles');

                $tenant = DB::table('tenants')->where('id', $activeTenantId)->first();
                if ($tenant) {
                    $user->tenant_name = $tenant->name;
                    $user->company_name = $tenant->name;
                    $user->tenant_logo_url = $tenant->logo_url ?? null;
                    $user->logo_url = $tenant->logo_url ?? null;
                }
            }

            /** @var JwtService $jwtService */
            $jwtService = app(JwtService::class);
            $newAccessToken = $jwtService->generateTokenForUser($user, [
                'sid' => $session->uuid,
                'client_id' => $session->client?->uuid,
                'tenant_id' => $activeTenantId,
                'permissions' => $session->permissions ?? [],
            ]);

            $response = $this->successResponse(
                message: 'Tokens refreshed successfully.',
                headers: [
                    'Cache-Control' => 'no-store',
                    'Pragma' => 'no-cache',
                ],
                extra: [
                    'access_token' => $newAccessToken,
                    'refresh_token' => $rotated['credential'],
                    'session_id' => $session->uuid,
                    'session_uuid' => $session->uuid,
                    'token_type' => 'Bearer',
                    'expires_in' => $jwtService->getTtlSeconds(),
                    'user' => new UserResource($user),
                ]
            );
            $response->withCookie($this->buildRefreshTokenCookie($request, $rotated['credential']));

            return $response;
        }

        /** @var JwtService $jwtService */
        $jwtService = app(JwtService::class);
        $payload = $jwtService->verifyRefreshToken($refreshToken);

        if (! $payload) {
            return $this->unauthorizedResponse(
                'Invalid, expired, or revoked refresh token.',
                ResponseCode::INVALID_REFRESH_TOKEN
            );
        }

        $userId = $payload['sub'] ?? null;
        $user = $userId ? User::find($userId) : null;

        if (! $user) {
            return $this->notFoundResponse(
                'User associated with this token was not found.',
                ResponseCode::USER_NOT_FOUND
            );
        }

        if (isset($user->is_active) && ! (bool) $user->is_active) {
            return $this->forbiddenResponse(
                'User account is deactivated.',
                ResponseCode::ACCOUNT_INACTIVE
            );
        }

        if ($user->isLockedOut()) {
            $lockoutExpire = (int) Cache::get('auth:login_lockout_expire:'.$user->id, now()->addMinutes(15)->timestamp);
            $remaining = max(1, $lockoutExpire - now()->timestamp);

            return $this->errorResponse(
                "Account is temporarily locked out. Please try again in {$remaining} seconds.",
                HttpStatus::LOCKED,
                ResponseCode::ACCOUNT_LOCKED_OUT
            );
        }

        // Token Rotation: atomically consume previous refresh token to prevent replay attacks & race conditions
        if (isset($payload['jti'])) {
            $remainingSeconds = max(1, ($payload['exp'] ?? time()) - time());
            $consumed = Cache::add("consumed_refresh:{$payload['jti']}", true, $remainingSeconds);
            if (! $consumed) {
                return $this->unauthorizedResponse(
                    'Refresh token has already been consumed or invalidated.',
                    ResponseCode::INVALID_REFRESH_TOKEN
                );
            }
            $jwtService->revokeToken($payload['jti'], $remainingSeconds);
        }

        if ($user->tenant_id) {
            $tenant = DB::table('tenants')->where('id', $user->tenant_id)->first();
            if ($tenant) {
                $user->tenant_name = $tenant->name;
                $user->company_name = $tenant->name;
                $user->tenant_logo_url = $tenant->logo_url ?? null;
                $user->logo_url = $tenant->logo_url ?? null;
            }
        }

        $claims = array_intersect_key($payload, array_flip(['sid', 'scope', 'is_pos_session', 'trusted_device_id']));
        if (! empty($payload['is_pos_session']) || ($payload['scope'] ?? null) === 'pos') {
            $claims['permissions'] = ['pos:access', 'pos:sales', 'pos:orders', 'pos:cashier'];
        }
        $newAccessToken = $jwtService->generateTokenForUser($user, $claims);
        $newRefreshToken = $jwtService->generateRefreshTokenForUser($user, $claims);

        return $this->successResponse(
            message: 'Token refreshed successfully.',
            extra: [
                'access_token' => $newAccessToken,
                'refresh_token' => $newRefreshToken,
                'token_type' => 'Bearer',
                'expires_in' => $jwtService->getTtlSeconds(),
                'csrf_token' => $request->hasSession() ? $request->session()->token() : null,
                'user' => new UserResource($user),
            ]
        );
    }

    /**
     * Active Devices & Sessions Listing (grouped by recognized device installation).
     * GET /api/v1/auth/sessions
     */
    #[OpenApiResponse(status: 200, description: 'Sessions retrieved successfully', type: 'array{status: string, message: string, data: array<int, array{id: string, name: string, device_name: string, browser: string, platform: string, ip_address: ?string, user_agent: ?string, is_current: bool, last_used_at: ?string, created_at: ?string, location?: ?string}>}')]
    public function sessions(Request $request)
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;
        $currentSession = $request->attributes->get('user_session');
        if (! $currentSession instanceof UserSession) {
            $bearer = $request->bearerToken();
            if ($bearer && substr_count($bearer, '.') === 2) {
                $payload = app(JwtService::class)->verify($bearer);
                if (! empty($payload['sid']) && is_string($payload['sid'])) {
                    $currentSession = UserSession::where('user_id', $user->id)
                        ->where('uuid', $payload['sid'])
                        ->first();
                }
            }
        }

        $inactivityDays = $user->session_inactivity_days ?: 180;
        $devices = app(DeviceSessionService::class)->listDevicesWithSessions(
            $user,
            $currentSession instanceof UserSession ? $currentSession : null,
            $currentTokenId ? (int) $currentTokenId : null
        );

        return $this->successResponse(
            data: $devices,
            message: 'Sessions retrieved successfully.',
            extra: [
                'session_inactivity_days' => $inactivityDays,
                'available_inactivity_options' => [7, 30, 90, 180, 365],
            ]
        );
    }

    /**
     * Get Session Inactivity Timeout Settings.
     * GET /api/v1/auth/sessions/settings
     */
    public function getSessionSettings(Request $request)
    {
        $user = $request->user();

        return $this->successResponse(
            data: [
                'session_inactivity_days' => (int) ($user->session_inactivity_days ?: 180),
                'available_options' => [7, 30, 90, 180, 365],
            ],
            message: 'Session settings retrieved successfully.'
        );
    }

    /**
     * Update Session Inactivity Timeout Settings.
     * PUT /api/v1/auth/sessions/settings
     */
    public function updateSessionSettings(Request $request)
    {
        $validated = $request->validate([
            'session_inactivity_days' => ['required', 'integer', 'in:7,30,90,180,365'],
        ]);

        $user = $request->user();
        $user->session_inactivity_days = $validated['session_inactivity_days'];
        $user->save();

        return $this->successResponse(
            data: [
                'session_inactivity_days' => (int) $user->session_inactivity_days,
                'available_options' => [7, 30, 90, 180, 365],
            ],
            message: 'Session inactivity timeout updated successfully.'
        );
    }

    /**
     * Session Heartbeat Ping.
     * POST /api/v1/auth/sessions/ping
     */
    public function pingSession(Request $request)
    {
        $user = $request->user();
        $currentSession = $request->attributes->get('user_session');
        if ($currentSession instanceof UserSession) {
            $currentSession->touchLastSeen($request->ip(), $request->userAgent(), force: true);
        }

        $currentToken = $user->currentAccessToken();
        if ($currentToken && method_exists($currentToken, 'forceFill')) {
            $currentToken->forceFill([
                'last_used_at' => now(),
                'ip_address' => $request->ip(),
            ])->save();
        }

        return $this->successResponse(
            data: [
                'last_used_at' => now()->toIso8601String(),
                'is_active' => true,
            ],
            message: 'Heartbeat acknowledged.'
        );
    }

    /**
     * Remote Device or Session Revocation.
     * DELETE /api/v1/auth/sessions/{id}
     */
    #[OpenApiResponse(status: 200, description: 'Session terminated successfully', type: 'array{status: string, message: string}')]
    #[OpenApiResponse(status: 404, description: 'Session not found or already terminated', type: 'array{status: string, code: string, message: string}')]
    public function revokeSession(Request $request, $id)
    {
        $user = $request->user();
        $deleted = false;

        // 1. Revoke all active sessions under an owned UserDevice if {id} is a device UUID
        $device = UserDevice::where('user_id', $user->id)
            ->where('uuid', (string) $id)
            ->first();

        if ($device) {
            $revoked = app(DeviceSessionService::class)->revokeDevice($device, 'device_logout');
            if ($revoked > 0) {
                $deleted = true;
            }
        }

        // 2. Revoke specific UserSession if {id} is a session UUID or numeric ID
        if (! $deleted) {
            $userSession = UserSession::where('user_id', $user->id)
                ->where(function ($q) use ($id) {
                    $q->where('uuid', (string) $id);
                    if (is_numeric($id)) {
                        $q->orWhere('id', (int) $id);
                    }
                })->first();

            if ($userSession) {
                $userSession->revoke('remote_revocation');
                SharedSecurityStateService::publishSessionRevocation((string) $userSession->uuid, 'remote_revocation');
                $user->tokens()->where('name', 'jwt_session_'.$userSession->uuid)->delete();
                $deleted = true;
            }
        }

        // 3. Legacy fallback: revoke Sanctum PersonalAccessToken if numeric ID
        if (! $deleted && is_numeric($id)) {
            $session = PersonalAccessToken::where('id', (int) $id)
                ->where('tokenable_id', $user->id)
                ->whereIn('tokenable_type', [get_class($user), 'App\Models\User', 'user'])
                ->first();
            $tokenDeleted = $session ? $session->delete() : false;
            if ($tokenDeleted) {
                $deleted = true;
                if (! $session?->session_expires_at) {
                    app(JwtService::class)->revokeAllUserTokens($user->id);
                }
            }
        }

        if (! $deleted) {
            return $this->notFoundResponse('Session not found or already terminated.');
        }

        return $this->successResponse(message: 'Session terminated successfully.');
    }

    /**
     * Terminate all devices except current.
     * POST /api/v1/auth/logout-all-devices
     */
    #[OpenApiResponse(status: 200, description: 'Successfully terminated active session(s)', type: 'array{status: string, message: string, revoked_count: int}')]
    public function logoutAllDevices(Request $request)
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        // Resolve current session UUID (from middleware attribute or JWT sid)
        $currentSession = $request->attributes->get('user_session');
        $currentSid = $currentSession instanceof UserSession ? $currentSession->uuid : null;
        if (! $currentSid) {
            $token = $request->bearerToken();
            if ($token && substr_count($token, '.') === 2) {
                $payload = app(JwtService::class)->verify($token);
                $currentSid = $payload['sid'] ?? null;
            }
        }

        if (! $request->boolean('include_current') && ! $currentSid && ! $currentTokenId) {
            return response()->json([
                'status' => 'error',
                'code' => 'CURRENT_SESSION_UNIDENTIFIED',
                'message' => 'Cannot terminate other sessions because the current session could not be reliably identified.',
            ], 409);
        }

        $revokedSessions = 0;
        $revokeAllIncludingCurrent = (! $currentTokenId && ! $currentSid) || $request->boolean('include_current');

        $nextTokenVersion = DB::transaction(function () use ($user, $currentSid, $currentTokenId, $request, $revokeAllIncludingCurrent, &$revokedSessions, &$revokedTokens) {
            $sessionQuery = UserSession::where('user_id', $user->id)->whereNull('revoked_at');
            if ($currentSid && ! $request->boolean('include_current')) {
                $sessionQuery->where('uuid', '!=', $currentSid);
            }
            foreach ($sessionQuery->get() as $s) {
                $s->revoke('logout_all_devices');
                SharedSecurityStateService::publishSessionRevocation((string) $s->uuid, 'logout_all_devices');
                $revokedSessions++;
            }

            $query = $user->tokens();
            if ($currentTokenId && ! $request->boolean('include_current')) {
                $query->where('id', '!=', $currentTokenId);
            }
            $revokedTokens = $query->delete();

            if ($revokeAllIncludingCurrent && SchemaGuard::hasColumn('users', 'token_version')) {
                $freshUser = User::where('id', $user->id)->lockForUpdate()->first();
                $nextVer = ((int) ($freshUser?->token_version ?? 1)) + 1;
                DB::table('users')->where('id', $user->id)->update(['token_version' => $nextVer]);
                SharedSecurityStateService::publishUserTokenVersion((int) $user->id, $nextVer);

                return $nextVer;
            }

            return null;
        });

        $revokedCount = max($revokedSessions, $revokedTokens ?? 0);

        // Globally invalidate all existing stateless JWT tokens only if no current session is preserved
        /** @var JwtService $jwtService */
        $jwtService = app(JwtService::class);
        if ($revokeAllIncludingCurrent) {
            $jwtService->revokeAllUserTokens($user->id);
        }

        return $this->successResponse(
            message: "Successfully terminated {$revokedCount} active session(s).",
            extra: array_filter([
                'revoked_count' => $revokedCount,
                'token_version' => $nextTokenVersion,
            ], fn ($v) => $v !== null)
        );
    }

    /**
     * Verify Staff Invitation Link.
     * GET /api/v1/auth/verify-invite?token=...
     */
    #[OpenApiResponse(status: 200, description: 'Invitation is valid', type: 'array{status: string, message: string, data: array{email: string, role: string, tenant_name: string, outlet_name: string, expires_at: string}}')]
    #[OpenApiResponse(status: 404, description: 'Invalid, expired, or already accepted invitation link', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Missing invitation token', type: 'array{status: string, code: string, message: string}')]
    public function verifyInvite(Request $request)
    {
        $token = $request->query('token')
            ?: $request->header('token')
            ?: $request->header('Token')
            ?: $request->header('x-token')
            ?: $request->input('token');

        if ($token && str_starts_with($token, 'Bearer ')) {
            $token = trim(substr($token, 7));
        }

        if (! $token) {
            return $this->errorResponse(
                'Missing invitation token.',
                HttpStatus::UNPROCESSABLE_ENTITY
            );
        }

        $tokenHash = hash('sha256', $token);
        $invitation = DB::table('user_invitations')
            ->where('token_hash', $tokenHash)
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $invitation) {
            return $this->notFoundResponse(
                'Invalid, expired, or already accepted invitation link.'
            );
        }

        // Validate that role belongs to the invited tenant
        $role = null;
        if (! empty($invitation->role_id)) {
            $role = DB::table('roles')->where('id', $invitation->role_id)->first();
        }

        if (! $role) {
            return $this->errorResponse(
                'Role configured for this invitation was not found.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::ROLE_NOT_FOUND
            );
        }

        if ($role->tenant_id && (int) $role->tenant_id !== (int) $invitation->tenant_id) {
            return $this->errorResponse(
                'Role configured for this invitation does not belong to the invited tenant.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::FORBIDDEN
            );
        }

        // Validate that outlet belongs to the invited tenant
        $outlet = null;
        if (! empty($invitation->outlet_uuid)) {
            $outlet = DB::table('outlets')->where('uuid', $invitation->outlet_uuid)->first();
        } elseif (! empty($invitation->outlet_id)) {
            $outlet = DB::table('outlets')->where('id', $invitation->outlet_id)->first();
        }

        if ($outlet && $outlet->tenant_id && (int) $outlet->tenant_id !== (int) $invitation->tenant_id) {
            return $this->errorResponse(
                'Outlet configured for this invitation does not belong to the invited tenant.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::FORBIDDEN
            );
        }

        $tenant = $invitation->tenant_id ? DB::table('tenants')->where('id', $invitation->tenant_id)->first() : null;

        return $this->successResponse(
            data: [
                'email' => $invitation->email,
                'role' => $role->slug,
                'role_id' => $role->id,
                'tenant_name' => $tenant->name ?? 'CodeBridges Store Organization',
                'outlet_name' => $outlet->name ?? 'Primary Store',
                'outlet_uuid' => $outlet?->uuid ?? ($invitation->outlet_uuid ?? null),
                'expires_at' => $invitation->expires_at,
            ],
            message: 'Invitation is valid.'
        );
    }

    /**
     * Accept Invitation & Complete Staff Setup.
     * POST /api/v1/auth/accept-invite
     */
    #[OpenApiResponse(status: 200, description: 'Membership accepted (MFA required)', type: 'array{status: string, message: string, code?: string}')]
    #[OpenApiResponse(status: 201, description: 'Staff account setup completed successfully', type: 'array{status: string, message: string, access_token: string, refresh_token: string, token_type: string, expires_in: int, user: \App\Http\Resources\User\UserResource}')]
    #[OpenApiResponse(status: 403, description: 'Account suspended or forbidden', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Invalid or expired invitation link', type: 'array{status: string, code: string, message: string}')]
    public function acceptInvite(AcceptInviteRequest $request)
    {
        $validated = $request->validated();

        return DB::transaction(function () use ($validated, $request) {
            $tokenHash = hash('sha256', $validated['token']);
            $invitation = DB::table('user_invitations')
                ->where('token_hash', $tokenHash)
                ->whereNull('accepted_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (! $invitation) {
                return $this->errorResponse(
                    'Invalid or expired invitation link.',
                    HttpStatus::UNPROCESSABLE_ENTITY
                );
            }

            // Validate matching email if explicitly provided
            if (! empty($validated['email']) && strtolower(trim($invitation->email)) !== strtolower(trim($validated['email']))) {
                return $this->errorResponse(
                    'The provided email address does not match this invitation.',
                    HttpStatus::UNPROCESSABLE_ENTITY,
                    ResponseCode::INVALID_CREDENTIALS
                );
            }

            // Attach or create the user identity
            $existingUser = DB::table('users')->where('email', $invitation->email)->first();
            if ($existingUser) {
                // Preserve account suspension
                if (isset($existingUser->is_active) && ! (bool) $existingUser->is_active) {
                    return $this->forbiddenResponse(
                        'This account has been suspended. Please contact your organization administrator.',
                        ResponseCode::ACCOUNT_SUSPENDED
                    );
                }

                // If not authenticated, require password verification
                $authenticatedUser = $request->user();
                if (! $authenticatedUser || $authenticatedUser->id !== $existingUser->id) {
                    if (! Hash::check($validated['password'], $existingUser->password)) {
                        return $this->errorResponse(
                            'Existing account password verification failed.',
                            HttpStatus::UNPROCESSABLE_ENTITY,
                            ResponseCode::INVALID_PASSWORD
                        );
                    }
                }

                $userUpdates = [
                    'name' => $validated['name'] ?? $existingUser->name,
                    'updated_at' => now(),
                ];
                if (! empty($validated['phone'])) {
                    $userUpdates['phone'] = $validated['phone'];
                }
                DB::table('users')->where('id', $existingUser->id)->update($userUpdates);
                $user = User::find($existingUser->id);
            } else {
                $user = User::create([
                    'uuid' => (string) Str::uuid(),
                    'name' => $validated['name'],
                    'email' => $invitation->email,
                    'phone' => $validated['phone'] ?? null,
                    'password' => Hash::make($validated['password']),
                    'is_active' => true,
                ]);
            }

            // Resolve role within tenant or global scope; reject if not found
            $role = null;
            if (! empty($invitation->role_id)) {
                $role = DB::table('roles')->where('id', $invitation->role_id)->first();
            }

            if (! $role) {
                return $this->errorResponse(
                    'Configured role for this invitation was not found.',
                    HttpStatus::UNPROCESSABLE_ENTITY,
                    ResponseCode::ROLE_NOT_FOUND
                );
            }

            // Enforce: Role must belong to the invited tenant (or global system role)
            if ($role->tenant_id && (int) $role->tenant_id !== (int) $invitation->tenant_id) {
                return $this->errorResponse(
                    'Configured role does not belong to the invited tenant.',
                    HttpStatus::UNPROCESSABLE_ENTITY,
                    ResponseCode::FORBIDDEN
                );
            }
            $roleId = $role->id;

            $tenantUser = TenantUser::firstOrCreate(
                ['tenant_id' => $invitation->tenant_id, 'user_id' => $user->id],
                ['status' => 'active', 'joined_at' => now()]
            );

            DB::table('user_roles')->updateOrInsert(
                ['tenant_id' => $invitation->tenant_id, 'user_id' => $user->id, 'role_id' => $roleId],
                [
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            // Enforce: Outlet must belong to the invited tenant
            $outletUuid = $invitation->outlet_uuid ?? null;
            if (! $outletUuid && ! empty($invitation->outlet_id)) {
                $outletUuid = DB::table('outlets')->where('id', $invitation->outlet_id)->value('uuid');
            }

            if ($outletUuid) {
                $outlet = DB::table('outlets')->where('uuid', $outletUuid)->first();
                if ($outlet && $outlet->tenant_id && (int) $outlet->tenant_id !== (int) $invitation->tenant_id) {
                    return $this->errorResponse(
                        'Configured outlet does not belong to the invited tenant.',
                        HttpStatus::UNPROCESSABLE_ENTITY,
                        ResponseCode::FORBIDDEN
                    );
                }

                if ($tenantUser) {
                    TenantUserOutlet::firstOrCreate(
                        ['tenant_user_id' => $tenantUser->id, 'outlet_uuid' => $outletUuid],
                        ['is_active' => true]
                    );
                }
            }

            if (! empty($validated['pin_code'])) {
                UserPosPin::updateOrCreate(
                    ['tenant_id' => $invitation->tenant_id, 'user_id' => $user->id],
                    [
                        'pin_hash' => Hash::make((string) $validated['pin_code']),
                        'is_active' => true,
                        'failed_attempts' => 0,
                        'updated_at' => now(),
                    ]
                );
            }

            // Mark invitation as accepted
            DB::table('user_invitations')->where('id', $invitation->id)->update([
                'accepted_at' => now(),
                'updated_at' => now(),
            ]);

            // Check if user has MFA enabled before issuing tokens
            if ((bool) ($user->two_factor_enabled ?? false)) {
                return $this->successResponse(
                    message: 'Membership accepted. Two-factor authentication is required to sign in.',
                    extra: [
                        'status' => 'requires_mfa',
                        'code' => ResponseCode::TWO_FACTOR_REQUIRED,
                    ]
                );
            }

            // Bind accepted workspace context before issuing JWTs and building UserResource
            $user->pendingTenantId = (int) $invitation->tenant_id;
            if (! empty($outletUuid)) {
                $user->pendingOutletUuid = $outletUuid;
            }

            /** @var JwtService $jwtService */
            $jwtService = app(JwtService::class);
            $jwtToken = $jwtService->generateTokenForUser($user);
            $refreshToken = $jwtService->generateRefreshTokenForUser($user);
            $expiresAt = now()->addSeconds($jwtService->getRefreshTtlSeconds());
            $tokenResult = $user->createToken('POS Web Portal', ['*'], $expiresAt);
            $jwtService->bindSession($tokenResult->accessToken);
            $jwtToken = $jwtService->generateTokenForUser($user, ['sid' => (string) $tokenResult->accessToken->id]);
            $refreshToken = $jwtService->generateRefreshTokenForUser($user, ['sid' => (string) $tokenResult->accessToken->id]);

            Auth::setUser($user);
            $request->setUserResolver(fn () => $user);
            $request->attributes->set('auth_user_id', $user->id);
            $request->attributes->set('auth_tenant_id', $user->tenant_id);

            $this->recordAuditLog(
                action: 'auth.invite_accepted',
                module: 'auth',
                entityType: 'user_invitation',
                entityId: (string) $invitation->id,
                details: "User {$user->email} accepted staff invitation into tenant #{$invitation->tenant_id}",
                userId: $user->id,
                userName: $user->name,
                tenantId: $invitation->tenant_id
            );

            return $this->createdResponse(
                message: 'Staff account setup completed successfully. Welcome aboard!',
                extra: [
                    'access_token' => $jwtToken,
                    'refresh_token' => $refreshToken,
                    'token_type' => 'Bearer',
                    'expires_in' => $jwtService->getTtlSeconds(),
                    'user' => new UserResource($user),
                ]
            );
        });
    }

    /**
     * Two-Factor Authentication Management.
     * POST /api/v1/auth/2fa/toggle
     */
    #[OpenApiResponse(status: 200, description: 'Two-Factor Authentication disabled', type: 'array{status: string, message: string, two_factor_enabled: bool}')]
    #[OpenApiResponse(status: 401, description: 'Unauthenticated', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Current password required or 2FA enrollment incomplete', type: 'array{status: string, code: string, message: string}')]
    public function toggle2fa(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->unauthorizedResponse();
        }

        $request->validate([
            'enable' => ['required', 'boolean'],
            'password' => ['nullable', 'string'],
        ]);

        $enable = $request->boolean('enable');

        if ($enable) {
            return $this->errorResponse(
                'Two-factor enrollment and code verification must be completed before enabling 2FA.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::TWO_FACTOR_ENROLLMENT_REQUIRED
            );
        }

        // Reauthentication check when disabling 2FA
        if ($user->password && (! isset($request->password) || ! Hash::check($request->password, $user->password))) {
            return $this->errorResponse(
                'Current password is required to disable Two-Factor Authentication.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::INVALID_PASSWORD
            );
        }

        $user->forceFill([
            'two_factor_enabled' => false,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return $this->successResponse(
            message: 'Two-Factor Authentication disabled.',
            extra: [
                'two_factor_enabled' => false,
            ]
        );
    }

    /**
     * Send or Resend Email Verification Link & 6-digit Code.
     * POST /api/v1/auth/email/verification-notification
     */
    #[OpenApiResponse(status: 200, description: 'Verification request received', type: 'array{status: string, message: string, mailpit_url?: string, email_verified_at?: string}')]
    public function sendVerificationNotification(SendVerificationLinkRequest $request)
    {
        $ipThrottleKey = 'auth:send_verification:ip:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($ipThrottleKey, 5)) {
            return $this->tooManyAttemptsResponse(RateLimiter::availableIn($ipThrottleKey), 'TOO_MANY_ATTEMPTS');
        }
        RateLimiter::hit($ipThrottleKey, 300);

        $actor = $request->user();
        $user = $actor ?? User::where('email', strtolower($request->validated('email')))->first();
        if ($actor && $actor->hasVerifiedEmail()) {
            return $this->successResponse(
                message: 'This email address is already verified.',
                headers: ['Cache-Control' => 'no-store'],
                extra: ['status' => 'already_verified', 'email_verified_at' => $actor->email_verified_at]
            );
        }

        if ($user && ! $user->hasVerifiedEmail()) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                Log::warning('Email verification dispatch failed', ['exception_class' => $e::class]);
                if ($actor) {
                    return $this->errorResponse('Unable to dispatch verification email.', HttpStatus::SERVICE_UNAVAILABLE);
                }
            }
        }

        // A guest receives the same response for missing, verified and pending accounts.
        $local = app()->environment(['local', 'testing']);

        return $this->successResponse(
            message: $local
                ? 'If this account needs verification, please check your Mailpit inbox.'
                : 'If this account needs verification, please check your email inbox.',
            headers: ['Cache-Control' => 'no-store'],
            extra: $local ? ['mailpit_url' => config('mail.mailpit_url')] : []
        );
    }

    /**
     * Generate a signed email verification link and dispatch the verification email.
     * POST /api/v1/auth/email/create-link
     * POST /api/v1/auth/email/send-link
     */
    #[OpenApiResponse(status: 200, description: 'Verification link created and verification email sent', type: 'array{status: string, message: string, email: string, expires_at: string, otp_expires_at: string|null, mail_sent: bool, mailpit_url?: string}')]
    #[OpenApiResponse(status: 404, description: 'User account not found', type: 'array{status: string, code: string, message: string}')]
    public function createVerificationLink(SendVerificationLinkRequest $request)
    {
        $user = $request->user() ?? User::where('email', strtolower($request->validated('email')))->first();
        if (! $user) {
            return $this->notFoundResponse('User account not found.');
        }

        if ($user->hasVerifiedEmail()) {
            return $this->successResponse(
                message: 'This email address is already verified.',
                extra: [
                    'status' => 'already_verified',
                    'email_verified_at' => $user->email_verified_at,
                ]
            );
        }

        // Rate limit link creation by IP / target email (10 attempts / 10 minutes)
        $rateLimitKey = 'auth:create_verify_link:'.hash('sha256', (string) ($request->ip().'|'.$user->email));
        if (RateLimiter::tooManyAttempts($rateLimitKey, 10)) {
            return $this->tooManyAttemptsResponse(RateLimiter::availableIn($rateLimitKey), 'TOO_MANY_ATTEMPTS');
        }
        RateLimiter::hit($rateLimitKey, 600);

        $expireMinutes = (int) config('auth.verification.expire', 60);
        $expiresAt = now()->addMinutes($expireMinutes);
        $verificationUrl = $user->createEmailVerificationUrl($expireMinutes);

        $otpExpiresAt = null;
        if ($request->boolean('send_mail', true)) {
            try {
                $otpExpiresAt = $user->dispatchVerificationLink($verificationUrl);
            } catch (\Throwable $e) {
                Log::warning('Email verification dispatch failed', ['exception_class' => $e::class]);
            }
        }

        $mailSent = $otpExpiresAt !== null;
        $isLocalMail = app()->environment(['local', 'testing']);
        $extra = [
            'email' => $user->email,
            'expires_at' => $expiresAt->toIso8601String(),
            'otp_expires_at' => $otpExpiresAt?->toIso8601String(),
            'mail_sent' => $mailSent,
        ];

        if ($isLocalMail) {
            $extra['mailpit_url'] = config('mail.mailpit_url');
        }

        // Security: Deliver verification credentials through email only.
        // Never leak verification_link or verification_code in API JSON responses.
        return $this->successResponse(
            message: $mailSent
                ? ($isLocalMail
                    ? 'Verification link created and email dispatched to Mailpit.'
                    : 'Verification link created and verification email sent. Please check your inbox.')
                : 'Verification link created successfully.',
            headers: ['Cache-Control' => 'no-store'],
            extra: $extra
        );
    }

    /**
     * Preview Email Verification Template.
     * GET /api/v1/auth/email/template-preview
     */
    public function previewEmailTemplate(Request $request)
    {
        abort_unless(app()->environment('local'), 404);

        $mockUser = (object) [
            'name' => $request->input('name', 'Alex Johnson'),
            'email' => $request->input('email', 'alex.johnson@codebridge.dev'),
        ];

        $verificationUrl = url('/api/v1/auth/email/verify/1/samplehash1234567890abcdef');
        $code = $request->input('code', '584920');
        $expireMinutes = (int) config('auth.verification.expire', 60);

        return response()->view('emails.verify-email', [
            'user' => $mockUser,
            'verificationUrl' => $verificationUrl,
            'code' => $code,
            'expireMinutes' => $expireMinutes,
        ]);
    }

    /**
     * Verify Email Address via Signed Verification Link.
     * GET /api/v1/auth/email/verify/{id}/{hash}
     */
    #[OpenApiResponse(status: 200, description: 'Email address verified or already verified', type: 'array{status: string, message: string, status?: string, email_verified_at?: string}')]
    #[OpenApiResponse(status: 403, description: 'Invalid or expired verification hash', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 404, description: 'User not found', type: 'array{status: string, code: string, message: string}')]
    public function verifyEmail(Request $request, $id, $hash)
    {
        // Enforce Laravel signed route verification while allowing optional redirect_url parameter
        if (! URL::hasValidSignature($request, true, ['redirect_url'])) {
            return $this->forbiddenResponse(
                'The email verification link is invalid, expired, or tampered.',
                ResponseCode::INVALID_VERIFICATION_HASH
            );
        }

        $user = User::find($id);

        if (! $user) {
            return $this->notFoundResponse('User not found.');
        }

        if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            return $this->forbiddenResponse(
                'The email verification link is invalid or corrupted.',
                ResponseCode::INVALID_VERIFICATION_HASH
            );
        }

        if ($user->hasVerifiedEmail()) {
            if ($request->filled('redirect_url')) {
                $safeRedirect = $this->getSafeRedirectUrl($request->query('redirect_url'));

                return redirect($safeRedirect.(str_contains($safeRedirect, '?') ? '&' : '?').'verified=1');
            }

            return $this->successResponse(
                message: 'Email address is already verified.',
                extra: [
                    'status' => 'already_verified',
                    'email_verified_at' => $user->email_verified_at,
                ]
            );
        }

        $user->markEmailAsVerified();
        Cache::forget("auth:email_verify_code:{$user->id}");

        Auth::setUser($user);
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_tenant_id', $user->tenant_id);

        $this->recordAuditLog(
            action: 'auth.email_verified',
            module: 'auth',
            entityType: 'user',
            entityId: (string) $user->id,
            details: "Email address {$user->email} verified via signed URL",
            userId: $user->id,
            userName: $user->name,
            tenantId: $user->tenant_id
        );

        if ($request->filled('redirect_url')) {
            $safeRedirect = $this->getSafeRedirectUrl($request->query('redirect_url'));

            return redirect($safeRedirect.(str_contains($safeRedirect, '?') ? '&' : '?').'verified=1');
        }

        return $this->successResponse(

            message: 'Email address verified successfully.',
            extra: [
                'email_verified_at' => $user->email_verified_at,
                'user' => new UserResource($user),
            ]
        );
    }

    /**
     * Verify Email Address via 6-digit OTP Code.
     * POST /api/v1/auth/email/verify-code
     */
    #[OpenApiResponse(status: 200, description: 'Email address verified successfully', type: 'array{status: string, message: string, email_verified_at: string, user: \App\Http\Resources\User\UserResource}')]
    #[OpenApiResponse(status: 404, description: 'User not found', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Invalid or expired verification code', type: 'array{status: string, code: string, message: string}')]
    public function verifyEmailCode(Request $request)
    {
        $request->validate([
            'email' => ['required', 'string'],
            'code' => ['required', 'string', 'size:6'],
        ]);

        $normalizedEmail = strtolower(trim($request->email));

        // Rate limit verification attempts (5 attempts per 15 minutes)
        $codeAttemptKey = 'auth:verify_code:'.hash('sha256', (string) ($request->ip().'|'.$normalizedEmail));
        if (RateLimiter::tooManyAttempts($codeAttemptKey, 5)) {
            return $this->tooManyAttemptsResponse(RateLimiter::availableIn($codeAttemptKey), 'TOO_MANY_ATTEMPTS');
        }

        $user = User::where('email', $normalizedEmail)->first();
        if (! $user) {
            RateLimiter::hit($codeAttemptKey, 900);

            return $this->notFoundResponse('User not found.');
        }

        // Minimal response without user details to prevent enumeration
        if ($user->hasVerifiedEmail()) {
            return $this->successResponse(
                message: 'Email address is already verified.',
                extra: [
                    'status' => 'already_verified',
                    'email_verified_at' => $user->email_verified_at,
                ]
            );
        }

        $cachedCode = Cache::get("auth:email_verify_code:{$user->id}");
        if (! $cachedCode || ! hash_equals((string) $cachedCode, trim($request->code))) {
            RateLimiter::hit($codeAttemptKey, 900);

            return $this->errorResponse(
                'The verification code is invalid or has expired.',
                HttpStatus::UNPROCESSABLE_ENTITY,
                ResponseCode::INVALID_CODE
            );
        }

        // Atomically consume code and clear rate limiter
        Cache::forget("auth:email_verify_code:{$user->id}");
        RateLimiter::clear($codeAttemptKey);

        $user->markEmailAsVerified();

        Auth::setUser($user);
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_tenant_id', $user->tenant_id);

        $this->recordAuditLog(
            action: 'auth.email_verified',
            module: 'auth',
            entityType: 'user',
            entityId: (string) $user->id,
            details: "Email address {$user->email} verified via 6-digit OTP code",
            userId: $user->id,
            userName: $user->name,
            tenantId: $user->tenant_id
        );

        return $this->successResponse(
            message: 'Email address verified successfully.',
            extra: [
                'email_verified_at' => $user->email_verified_at,
                'user' => new UserResource($user),
            ]
        );
    }

    /**
     * Check Email Verification Status for a User.
     * GET|POST /api/v1/auth/email/check
     */
    #[OpenApiResponse(status: 200, description: 'Email verification status checked', type: 'array{status: string, message: string, email: string, is_verified: bool, email_verified_at: ?string}')]
    #[OpenApiResponse(status: 404, description: 'User account not found', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Email address is required', type: 'array{status: string, code: string, message: string}')]
    public function checkEmailVerification(Request $request)
    {
        $email = $request->input('email') ?? $request->user()?->email;

        if (! $email) {
            return $this->errorResponse(
                'Email address is required.',
                HttpStatus::UNPROCESSABLE_ENTITY
            );
        }

        $user = User::where('email', trim($email))->first();
        if (! $user) {
            return $this->notFoundResponse('User account not found.');
        }

        return $this->successResponse(
            extra: [
                'email' => $user->email,
                'is_verified' => $user->hasVerifiedEmail(),
                'email_verified_at' => $user->email_verified_at,
            ]
        );
    }

    /**
     * Registration.
     * POST /api/v1/auth/register
     */
    #[OpenApiResponse(status: 201, description: 'User account registered successfully', type: 'array{status: string, message: string, access_token: string, refresh_token: string, token_type: string, expires_in: int, user: \App\Http\Resources\User\UserResource}')]
    public function register(RegisterRequest $request)
    {
        $rawEmail = $request->email;
        $rawPhone = $request->phone;
        $email = $rawEmail ? strtolower(trim((string) $rawEmail)) : null;
        $phone = $rawPhone ? trim((string) $rawPhone) : null;

        if (! $email && ! $phone) {
            return $this->errorResponse(
                'Please provide either an email address or a phone number.',
                HttpStatus::UNPROCESSABLE_ENTITY
            );
        }

        // Prevent account enumeration by using consistent rejection message for existing records
        $accountExists = false;
        if ($email && User::where('email', $email)->exists()) {
            $accountExists = true;
        }
        if ($phone && User::where('phone', $phone)->exists()) {
            $accountExists = true;
        }

        if ($accountExists) {
            return $this->errorResponse(
                'The provided email address or phone number is already registered.',
                HttpStatus::UNPROCESSABLE_ENTITY
            );
        }

        if (! $email && $phone) {
            $cleanedPhone = preg_replace('/[^0-9]/', '', $phone);
            $email = $cleanedPhone.'@phone.codebridges.com';
        }

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'name' => $request->name,
            'email' => $email,
            'password' => Hash::make($request->password),
            'role' => 'user',
            'phone' => $phone,
            'is_active' => true,
        ]);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) && ! str_ends_with($email, '@phone.codebridges.com')) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                Log::warning('Email verification dispatch failed', ['exception_class' => $e::class]);
            }
        }

        /** @var JwtService $jwtService */
        $jwtService = app(JwtService::class);
        $jwtToken = $jwtService->generateTokenForUser($user);
        $refreshToken = $jwtService->generateRefreshTokenForUser($user);
        $expiresAt = now()->addSeconds($jwtService->getRefreshTtlSeconds());
        $tokenResult = $user->createToken('pos_token', ['*'], $expiresAt);
        $plainToken = $tokenResult->plainTextToken;
        $jwtService->bindSession($tokenResult->accessToken);
        $jwtToken = $jwtService->generateTokenForUser($user, ['sid' => (string) $tokenResult->accessToken->id]);
        $refreshToken = $jwtService->generateRefreshTokenForUser($user, ['sid' => (string) $tokenResult->accessToken->id]);

        Auth::setUser($user);
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_tenant_id', $user->tenant_id);

        $this->recordAuditLog(
            action: 'auth.register',
            module: 'auth',
            entityType: 'user',
            entityId: (string) $user->id,
            details: "User registered account {$user->email}",
            userId: $user->id,
            userName: $user->name,
            tenantId: $user->tenant_id
        );

        return $this->createdResponse(
            message: 'User account registered successfully.',
            extra: [
                'access_token' => $jwtToken,
                'refresh_token' => $refreshToken,
                'token_type' => 'Bearer',
                'expires_in' => $jwtService->getTtlSeconds(),
                'csrf_token' => $request->hasSession() ? $request->session()->token() : null,
                'user' => new UserResource($user),
            ]
        );
    }

    /**
     * Resolve and verify the caller's tenant-scoped authorization context.
     * Auth-owned authorization contract for downstream microservices and session introspection.
     * GET /api/v1/auth/authorize-context
     */
    public function authorizeContext(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->unauthorizedResponse();
        }

        $recordDenied = function (string $reason, int $statusCode, ?int $tenantId = null) use ($request, $user): void {
            try {
                if (SchemaGuard::hasTable('security_events')) {
                    SecurityEvent::record(
                        eventType: 'tenant_access_denied',
                        ruleCode: 'SEC_TENANT_ACCESS_DENIED',
                        summary: "Authorization context denied: {$reason}",
                        severity: 'medium',
                        outcome: 'blocked',
                        confidence: 'confirmed',
                        userId: $user->id,
                        tenantId: $tenantId ?? $user->tenant_id,
                        request: $request,
                        statusCode: $statusCode
                    );
                }
            } catch (\Throwable) {
            }
        };

        if ($request->attributes->get('jwt_tenant_id_invalid')) {
            $recordDenied('Token contains an invalid tenant claim', 403);

            return response()->json([
                'status' => 'error',
                'authorized' => false,
                'code' => 'INVALID_TENANT_CONTEXT',
                'message' => 'Token contains an invalid tenant identifier.',
            ], 403);
        }

        $rawRequestedTenant = $request->header('X-Tenant-Id');
        if ($rawRequestedTenant === null || $rawRequestedTenant === '') {
            $rawRequestedTenant = $request->query('tenant_id');
        }

        $requestedTenantId = null;
        $requestedTenantScope = null;

        if ($rawRequestedTenant !== null && $rawRequestedTenant !== '') {
            $trimmedTenant = trim((string) $rawRequestedTenant);
            if ($trimmedTenant === 'all') {
                if (! UserAuthorizationService::hasPlatformSuperAdminRole($user)) {
                    $recordDenied('Non-super-admin requested cross-tenant wildcard scope', 403);

                    return response()->json([
                        'status' => 'error',
                        'authorized' => false,
                        'code' => 'TENANT_CONTEXT_MISMATCH',
                        'message' => 'Access denied: Cross-tenant queries are restricted to super administrators.',
                    ], 403);
                }
                $requestedTenantScope = 'all';
            } elseif (ctype_digit($trimmedTenant) && (int) $trimmedTenant > 0) {
                $requestedTenantId = (int) $trimmedTenant;
            } else {
                $recordDenied('Malformed tenant identifier supplied', 403);

                return response()->json([
                    'status' => 'error',
                    'authorized' => false,
                    'code' => 'INVALID_TENANT_CONTEXT',
                    'message' => 'Invalid tenant identifier supplied.',
                ], 403);
            }
        }

        $claimTenantId = $request->attributes->get('jwt_tenant_id');
        $context = UserAuthorizationService::resolveAuthorizationContext(
            $user,
            $requestedTenantId,
            is_numeric($claimTenantId) ? (int) $claimTenantId : null,
            $requestedTenantScope !== 'all'
        );

        if (! $context['authorized']) {
            $statusCode = (int) ($context['status'] ?? 403);
            if ($statusCode === 403) {
                $recordDenied(
                    (string) ($context['message'] ?? 'Tenant context denied'),
                    403,
                    isset($context['tenant_id']) ? (int) $context['tenant_id'] : null
                );
            }

            return response()->json([
                'status' => 'error',
                'authorized' => false,
                'code' => $context['code'] ?? 'UNAUTHORIZED',
                'message' => $context['message'] ?? 'Unauthorized.',
            ], $statusCode);
        }

        $isPosSession = (bool) $request->attributes->get('is_pos_session', false);
        /** @var ModuleEntitlementService $entitlements */
        $entitlements = app(ModuleEntitlementService::class);
        $effectiveTenantId = $requestedTenantScope === 'all' ? null : (is_numeric($context['tenant_id']) ? (int) $context['tenant_id'] : null);

        return response()->json([
            'status' => 'success',
            'authorized' => true,
            'data' => [
                'user_id' => $context['user_id'],
                'tenant_id' => $effectiveTenantId,
                'tenant_status' => $requestedTenantScope === 'all' ? null : $context['tenant_status'],
                'requested_tenant_scope' => $requestedTenantScope,
                'membership_status' => $context['membership_status'],
                'outlet_id' => $context['outlet_id'],
                'outlet_uuid' => $context['outlet_uuid'],
                'role' => $context['role'],
                'roles' => $context['roles'],
                'is_super_admin' => $context['is_super_admin'],
                'is_platform_super_admin' => $context['is_platform_super_admin'],
                'permissions' => $context['permissions'],
                'enabled_modules' => $entitlements->getAuthorizedModules($effectiveTenantId),
                'disabled_modules' => $entitlements->getGloballyDisabledModules(),
                'is_pos_session' => $isPosSession,
            ],
        ], 200);
    }

    /**
     * Get currently authenticated user details.
     * GET /api/v1/me
     */
    #[OpenApiResponse(status: 200, description: 'Authenticated user profile', type: 'array{status: string, message: string, user: \App\Http\Resources\User\UserResource}')]
    public function me(Request $request)
    {
        $user = $request->user();
        $sessionTenantId = $request->attributes->get('user_session')?->tenant_id;
        $activeTenantId = $sessionTenantId ?: $user?->tenant_id;

        if ($user && $activeTenantId) {
            $user->requestTenantId = (int) $activeTenantId;
            $tenant = DB::table('tenants')->where('id', (int) $activeTenantId)->first();
            if ($tenant) {
                $user->tenant_name = $tenant->name;
                $user->company_name = $tenant->name;
                $user->tenant_logo_url = $tenant->logo_url ?? null;
                $user->logo_url = $tenant->logo_url ?? null;
            }
        }

        return $this->successResponse(

            extra: [
                'user' => new UserResource($user),
            ]
        );
    }

    /**
     * List all active organizations the authenticated user belongs to.
     * GET /api/v1/auth/organizations
     */
    public function organizations(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->unauthorizedResponse();
        }

        $memberships = DB::table('tenant_users as tu')
            ->join('tenants as t', 't.id', '=', 'tu.tenant_id')
            ->where('tu.user_id', $user->id)
            ->where('tu.status', 'active')
            ->where(function ($q) {
                $q->whereNull('t.status')
                    ->orWhereNotIn('t.status', ['suspended', 'deleted']);
            })
            ->select([
                't.id',
                't.uuid',
                't.name',
                't.slug',
                't.logo_url',
                't.status as tenant_status',
                'tu.status as membership_status',
            ])
            ->orderBy('t.name')
            ->get();

        $tenantIds = $memberships->pluck('id')->all();
        $rolesByTenant = [];
        if (! empty($tenantIds)) {
            $roleRows = DB::table('user_roles as ur')
                ->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->where('ur.user_id', $user->id)
                ->where('ur.is_active', true)
                ->whereIn('ur.tenant_id', $tenantIds)
                ->select(['ur.tenant_id', 'r.slug', 'r.name'])
                ->get();

            foreach ($roleRows as $row) {
                $tid = (int) $row->tenant_id;
                $rolesByTenant[$tid][] = ['slug' => $row->slug, 'name' => $row->name];
            }
        }

        $sessionTenantId = $request->attributes->get('user_session')?->tenant_id;
        $activeTenantId = $sessionTenantId
            ? (int) $sessionTenantId
            : ($user->tenant_id ? (int) $user->tenant_id : null);

        $data = $memberships->map(function ($m) use ($rolesByTenant, $activeTenantId) {
            $tid = (int) $m->id;
            $roleEntries = $rolesByTenant[$tid] ?? [];
            $sortedSlugs = UserAuthorizationService::sortRoleSlugs(array_column($roleEntries, 'slug'));
            $primarySlug = $sortedSlugs[0] ?? 'employee';
            $primaryName = collect($roleEntries)->firstWhere('slug', $primarySlug)['name'] ?? ucfirst(str_replace('_', ' ', $primarySlug));

            return [
                'id' => $tid,
                'uuid' => $m->uuid ?? null,
                'name' => $m->name,
                'slug' => $m->slug ?? null,
                'logo_url' => $m->logo_url ?? null,
                'role_slug' => $primarySlug,
                'role_name' => $primaryName,
                'is_active' => $activeTenantId !== null && $tid === $activeTenantId,
            ];
        })->values()->all();

        return $this->successResponse(
            data: $data,
            extra: [
                'active_tenant_id' => $activeTenantId,
            ]
        );
    }

    /**
     * Switch the authenticated user's active organization context and issue a tenant-scoped JWT.
     * POST /api/v1/auth/switch-organization
     */
    public function switchOrganization(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->unauthorizedResponse();
        }

        $validated = $request->validate([
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
        ]);

        $targetTenantId = (int) $validated['tenant_id'];
        $isSuperAdmin = UserAuthorizationService::hasPlatformSuperAdminRole($user);

        if (! $isSuperAdmin) {
            $hasMembership = DB::table('tenant_users')
                ->where('user_id', $user->id)
                ->where('tenant_id', $targetTenantId)
                ->where('status', 'active')
                ->exists();

            if (! $hasMembership) {
                return $this->forbiddenResponse('You do not have active membership in the requested organization.');
            }
        }

        $tenant = DB::table('tenants')->where('id', $targetTenantId)->first();
        if (! $tenant || in_array(strtolower((string) ($tenant->status ?? '')), ['suspended', 'deleted'], true)) {
            return $this->errorResponse('The selected organization is unavailable.', 422);
        }

        $user->requestTenantId = $targetTenantId;
        $user->pendingTenantId = $targetTenantId;
        $user->unsetRelation('roles');

        $client = $request->attributes->get('api_client');
        if (! $client) {
            $clientKey = $request->header('X-Client-Key') ?? $request->header('X-App-Key') ?? $request->input('client_key');
            if ($clientKey) {
                $client = ApiClient::where('client_key', $clientKey)->active()->first();
            }
            if (! $client) {
                $client = ApiClient::where('client_key', 'client_web_admin_cb2026')->first() ?? ApiClient::first();
            }
            if (! $client) {
                $client = ApiClient::create([
                    'name' => 'Default Platform Client',
                    'client_key' => 'client_web_admin_cb2026',
                    'client_type' => 'first_party',
                    'is_active' => true,
                ]);
            }
        }

        $sessionPermissions = method_exists($user, 'getAllPermissions')
            ? $user->getAllPermissions()->pluck('name')->values()->toArray()
            : [];

        /** @var DeviceSessionService $deviceSessionService */
        $deviceSessionService = app(DeviceSessionService::class);
        $sessionBundle = $deviceSessionService->createAuthenticatedSession(
            user: $user,
            client: $client,
            request: $request,
            tenantId: $targetTenantId,
            permissions: $sessionPermissions,
            amr: ['pwd'],
            createPat: true
        );

        /** @var JwtService $jwtService */
        $jwtService = app(JwtService::class);

        $user->tenant_name = $tenant->name;
        $user->company_name = $tenant->name;
        $user->tenant_logo_url = $tenant->logo_url ?? null;
        $user->logo_url = $tenant->logo_url ?? null;

        $this->recordAuditLog(
            action: 'auth.switch_organization',
            module: 'auth',
            entityType: 'tenant',
            entityId: (string) $targetTenantId,
            details: "User {$user->email} switched active organization to {$tenant->name}",
            userId: $user->id,
            userName: $user->name,
            tenantId: $targetTenantId
        );

        $response = $this->successResponse(
            message: 'Switched organization successfully.',
            headers: [
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
            ],
            extra: [
                'access_token' => $sessionBundle['access_token'],
                'refresh_token' => $sessionBundle['refresh_token'],
                'session_id' => $sessionBundle['session']->uuid,
                'session_uuid' => $sessionBundle['session']->uuid,
                'token_type' => 'Bearer',
                'expires_in' => $jwtService->getTtlSeconds(),
                'user' => new UserResource($user),
            ]
        );

        if (! empty($sessionBundle['cookie'])) {
            $response->withCookie($sessionBundle['cookie']);
        }
        if (! empty($sessionBundle['refresh_cookie'])) {
            $response->withCookie($sessionBundle['refresh_cookie']);
        }

        return $response;
    }

    /**
     * [BD-0171] Update authenticated user's preferred interface language (en / km).
     * PATCH /api/v1/me/language
     */
    public function updateLanguagePreference(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->unauthorizedResponse();
        }

        $validated = $request->validate([
            'language' => 'required|string|in:en,km',
        ]);

        if (Schema::hasColumn('users', 'preferred_language')) {
            $user->preferred_language = $validated['language'];
            $user->save();
        }

        App::setLocale($validated['language']);

        return $this->successResponse(
            message: __('messages.language_updated'),
            extra: [
                'preferred_language' => $validated['language'],
            ]
        );
    }

    /**
     * Update user .
     * PUT|POST /api/v1/auth/profile
     */
    #[OpenApiResponse(status: 200, description: 'Profile updated successfully', type: 'array{status: string, message: string, user: \App\Http\Resources\User\UserResource}')]
    #[OpenApiResponse(status: 401, description: 'Unauthenticated', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Tenant membership required for PIN update', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 500, description: 'Failed to store avatar image', type: 'array{status: string, code: string, message: string}')]
    public function update(UpdateProfileRequest $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->unauthorizedResponse();
        }

        $validated = $request->validated();

        $updateData = [];
        if (isset($validated['name'])) {
            $updateData['name'] = trim($validated['name']);
        }
        if (array_key_exists('phone', $validated)) {
            $updateData['phone'] = $validated['phone'];
        }

        // Secure PIN update: Require explicit tenant membership, hash with bcrypt
        if (! empty($validated['pin_code'])) {
            if (empty($user->tenant_id)) {
                return $this->errorResponse(
                    'Setting a POS PIN requires an active tenant membership.',
                    HttpStatus::UNPROCESSABLE_ENTITY,
                    ResponseCode::TENANT_REQUIRED
                );
            }

            UserPosPin::updateOrCreate(
                ['tenant_id' => $user->tenant_id, 'user_id' => $user->id],
                [
                    'pin_hash' => Hash::make((string) $validated['pin_code']),
                    'is_active' => true,
                    'failed_attempts' => 0,
                    'updated_at' => now(),
                ]
            );
        }

        // Profile Image CRUD (MinIO S3 with WebP conversion & local fallback)
        $avatarFile = $request->file('avatar') ?? $request->file('avatar_url');

        // 1. Delete / Remove Avatar
        if ($request->boolean('remove_avatar') || ($request->has('avatar_url') && empty($request->avatar_url) && ! $avatarFile)) {
            app(ImageService::class)->deleteAvatar($user->avatar_url);
            $updateData['avatar_url'] = null;
        }
        // 2. Create / Update Avatar from File Upload (accepts both avatar_url and avatar)
        elseif ($avatarFile) {
            $uploadedUrl = null;

            try {
                /** @var ImageService $imageService */
                $imageService = app(ImageService::class);
                $uploadedUrl = $imageService->storeAvatar($avatarFile, $user->id, $user->avatar_url);
            } catch (\InvalidArgumentException $e) {
                return $this->errorResponse($e->getMessage(), HttpStatus::UNPROCESSABLE_ENTITY, ResponseCode::VALIDATION_ERROR);
            } catch (\Throwable $e) {
                Log::error('[updateProfile] Avatar upload failed: '.$e->getMessage());

                return $this->serverErrorResponse('Failed to store avatar image.');
            }

            $updateData['avatar_url'] = $uploadedUrl;
        }
        // 3. Create / Update Avatar from Direct URL or Base64 (converts Base64 to .webp -> MinIO)
        elseif ($request->has('avatar_url') && ! empty($request->avatar_url) && is_string($request->avatar_url)) {
            $url = $request->avatar_url;
            abort_unless(ImageService::isSafeImageUrlOrDataUri($url), 422, 'Unsupported avatar image.');
            if (stripos(trim($url), 'data:') === 0) {
                try {
                    /** @var ImageService $imageService */
                    $imageService = app(ImageService::class);
                    $url = $imageService->storeAvatar($url, $user->id, $user->avatar_url);
                } catch (\InvalidArgumentException $e) {
                    return $this->errorResponse($e->getMessage(), HttpStatus::UNPROCESSABLE_ENTITY, ResponseCode::VALIDATION_ERROR);
                } catch (\Throwable $e) {
                    Log::error('[updateProfile] Base64 avatar upload failed: '.$e->getMessage());

                    return $this->serverErrorResponse('Failed to process avatar image.');
                }
            }
            $updateData['avatar_url'] = $url;
        }

        $updateData['updated_at'] = now();

        DB::table('users')->where('id', $user->id)->update($updateData);

        $freshUser = User::find($user->id) ?? $user;
        if (! empty($uploadedUrl)) {
            $freshUser->avatar_url = $uploadedUrl;
        } elseif (array_key_exists('avatar_url', $updateData)) {
            $freshUser->avatar_url = $updateData['avatar_url'];
        }
        if ($freshUser && $freshUser->tenant_id) {
            $tenant = DB::table('tenants')->where('id', $freshUser->tenant_id)->first();
            if ($tenant) {
                $freshUser->tenant_name = $tenant->name;
                $freshUser->company_name = $tenant->name;
                $freshUser->tenant_logo_url = $tenant->logo_url ?? null;
                $freshUser->logo_url = $tenant->logo_url ?? null;
            }
        }

        Auth::setUser($user);
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_tenant_id', $user->tenant_id);

        $this->recordAuditLog(
            action: 'auth.profile_update',
            module: 'auth',
            entityType: 'user',
            entityId: (string) $user->id,
            details: 'User updated profile attributes',
            userId: $user->id,
            userName: $freshUser->name ?? $user->name,
            tenantId: $freshUser->tenant_id ?? $user->tenant_id
        );

        return $this->successResponse(
            message: 'Profile updated successfully.',
            extra: [
                'user' => new UserResource($freshUser),
            ]
        );
    }

    /**
     * Backward-compatible alias for update.
     */
    public function updateProfile(UpdateProfileRequest $request)
    {
        return $this->update($request);
    }

    /**
     * Upload User Profile Picture / Avatar (Isolated from profile update).
     * POST /api/v1/auth/upload-profile
     * POST /api/v1/auth/profile/avatar
     */
    #[OpenApiResponse(
        status: 200,
        description: 'Profile avatar uploaded and converted to WebP successfully',
        type: 'array{status: string, message: string, avatar_url: string}'
    )]
    #[OpenApiResponse(status: 401, description: 'Unauthenticated', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Validation error: image file required', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 500, description: 'Failed to process and store image', type: 'array{status: string, code: string, message: string}')]
    public function uploadProfile(UploadProfileImageRequest $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->unauthorizedResponse();
        }

        $avatarFile = $request->file('avatar') ?? $request->file('avatar_url');

        if (! $avatarFile && $request->filled('avatar_url') && is_string($request->avatar_url)) {
            $avatarFile = $request->avatar_url;
        }

        if (! $avatarFile) {
            return $this->errorResponse('Image file is required.', HttpStatus::UNPROCESSABLE_ENTITY, ResponseCode::VALIDATION_ERROR);
        }

        try {
            /** @var ImageService $imageService */
            $imageService = app(ImageService::class);
            $uploadedUrl = $imageService->storeAvatar($avatarFile, $user->id, $user->avatar_url);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), HttpStatus::UNPROCESSABLE_ENTITY, ResponseCode::VALIDATION_ERROR);
        } catch (\Throwable $e) {
            Log::error('[uploadProfile] Avatar upload failed: '.$e->getMessage());

            return $this->serverErrorResponse('Failed to store avatar image.');
        }

        DB::table('users')->where('id', $user->id)->update([
            'avatar_url' => $uploadedUrl,
            'updated_at' => now(),
        ]);

        $freshUser = User::find($user->id) ?? $user;
        if (! empty($uploadedUrl)) {
            $freshUser->avatar_url = $uploadedUrl;
        }
        if ($freshUser && $freshUser->tenant_id) {
            $tenant = DB::table('tenants')->where('id', $freshUser->tenant_id)->first();
            if ($tenant) {
                $freshUser->tenant_name = $tenant->name;
                $freshUser->company_name = $tenant->name;
                $freshUser->tenant_logo_url = $tenant->logo_url ?? null;
                $freshUser->logo_url = $tenant->logo_url ?? null;
            }
        }

        if ($freshUser) {
            Auth::setUser($freshUser);
            $request->setUserResolver(fn () => $freshUser);
            $request->attributes->set('auth_user_id', $freshUser->id);
            $request->attributes->set('auth_tenant_id', $freshUser->tenant_id);
        }

        $this->recordAuditLog(
            action: 'auth.avatar_upload',
            module: 'auth',
            entityType: 'user',
            entityId: (string) $user->id,
            details: 'User uploaded profile avatar to MinIO WebP',
            userId: $user->id,
            userName: $freshUser->name ?? $user->name,
            tenantId: $freshUser->tenant_id ?? $user->tenant_id
        );

        return $this->successResponse(
            message: 'Profile image uploaded successfully.',
            extra: [
                'avatar_url' => $uploadedUrl,
            ]
        );
    }

    /**
     * Update account password and invalidate existing active sessions.
     * PUT /api/v1/auth/password
     */
    #[OpenApiResponse(status: 200, description: 'Account password updated successfully', type: 'array{status: string, message: string}')]
    #[OpenApiResponse(status: 401, description: 'Unauthenticated', type: 'array{status: string, code: string, message: string}')]
    #[OpenApiResponse(status: 422, description: 'Current password provided is incorrect', type: 'array{status: string, code: string, message: string}')]
    public function updatePassword(UpdatePasswordRequest $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->unauthorizedResponse();
        }

        $validated = $request->validated();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return $this->errorResponse(
                'The current password you provided is incorrect.',
                HttpStatus::UNPROCESSABLE_ENTITY
            );
        }

        DB::table('users')->where('id', $user->id)->update([
            'password' => Hash::make($validated['new_password']),
            'updated_at' => now(),
        ]);

        // Revoke all personal access tokens for this user
        $user->tokens()->delete();

        // Revoke all enterprise UserSessions for this user
        foreach (UserSession::where('user_id', $user->id)->whereNull('revoked_at')->get() as $s) {
            $s->revoke('password_updated');
        }

        // Invalidate all active JWT and refresh tokens globally
        /** @var JwtService $jwtService */
        $jwtService = app(JwtService::class);
        $jwtService->revokeAllUserTokens($user->id);

        Auth::setUser($user);
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('auth_user_id', $user->id);
        $request->attributes->set('auth_tenant_id', $user->tenant_id);

        $this->recordAuditLog(
            action: 'auth.password_update',
            module: 'auth',
            entityType: 'user',
            entityId: (string) $user->id,
            details: 'User changed password and invalidated all active sessions',
            userId: $user->id,
            userName: $user->name,
            tenantId: $user->tenant_id
        );

        return $this->successResponse(message: 'Account password updated successfully.');
    }

    /**
     * User Logout & Token Revocation.
     * POST /api/v1/auth/logout
     */
    #[OpenApiResponse(status: 200, description: 'Logged out successfully', type: 'array{status: string, message: string}')]
    public function logout(Request $request)
    {
        $user = $request->user();
        if ($user) {
            Auth::setUser($user);
            $request->setUserResolver(fn () => $user);
            $request->attributes->set('auth_user_id', $user->id);
            $request->attributes->set('auth_tenant_id', $user->tenant_id);

            $this->recordAuditLog(
                action: 'auth.logout',
                module: 'auth',
                entityType: 'user',
                entityId: (string) $user->id,
                details: 'User logged out and session terminated',
                userId: $user->id,
                userName: $user->name,
                tenantId: $user->tenant_id
            );
        }

        $currentToken = $request->user()?->currentAccessToken();
        if ($currentToken && method_exists($currentToken, 'delete')) {
            $currentToken->delete();
        }

        // Revoke enterprise UserSession and refresh family if present in JWT claims
        $token = $request->bearerToken();
        if ($token && substr_count($token, '.') === 2) {
            /** @var JwtService $jwtService */
            $jwtService = app(JwtService::class);
            $payload = $jwtService->verify($token);
            if (! empty($payload['sid'])) {
                $sid = (string) $payload['sid'];
                if (Str::isUuid($sid)) {
                    $userSession = UserSession::where('uuid', $sid)->first();
                    if ($userSession) {
                        $userSession->revoke('user_logged_out');
                    }
                } elseif (is_numeric($sid) && $user) {
                    PersonalAccessToken::where('id', (int) $sid)
                        ->where('tokenable_id', $user->id)
                        ->whereIn('tokenable_type', [get_class($user), 'App\Models\User', 'user'])
                        ->delete();
                }
            }
            if (! empty($payload['jti'])) {
                $exp = $payload['exp'] ?? (time() + $jwtService->getTtlSeconds());
                $remainingTtl = max(0, $exp - time());
                $jwtService->revokeToken($payload['jti'], $remainingTtl);
                if (empty($payload['sid'])) {
                    $user?->tokens()->delete();
                    if ($user) {
                        $jwtService->revokeAllUserTokens($user->id);
                    }
                }
            }
        }

        $csrfToken = null;
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $csrfToken = $request->session()->token();
        }

        $response = $this->successResponse(
            message: 'Logged out successfully',
            headers: [
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
            ],
            extra: $csrfToken ? ['csrf_token' => $csrfToken] : []
        );

        foreach ($this->forgetRefreshTokenCookies($request) as $c) {
            $response->withCookie($c);
        }

        return $response;
    }

    /**
     * Validate and sanitize redirect_url against allowlisted frontend domains.
     * Prevents Open Redirect (CWE-601) vulnerabilities.
     */
    protected function getSafeRedirectUrl(?string $redirectUrl): ?string
    {
        if (empty($redirectUrl)) {
            return null;
        }

        $frontendUrl = config('app.frontend_url', 'http://localhost:3000');
        $allowedHosts = array_filter([
            parse_url($frontendUrl, PHP_URL_HOST),
            'codebridge-service.vercel.app',
            'localhost',
            '127.0.0.1',
            'codebridge.dev',
            'app.codebridge.dev',
        ]);

        $host = parse_url($redirectUrl, PHP_URL_HOST);
        $scheme = parse_url($redirectUrl, PHP_URL_SCHEME);

        // Allow safe relative paths
        if (! $host && str_starts_with($redirectUrl, '/') && ! str_starts_with($redirectUrl, '//')) {
            return $redirectUrl;
        }

        // Validate scheme and host against allowlist
        if ($scheme && in_array(strtolower($scheme), ['http', 'https'], true) && $host && in_array(strtolower($host), $allowedHosts, true)) {
            return $redirectUrl;
        }

        // Fallback to configured safe frontend URL
        return rtrim($frontendUrl, '/').'/auth/login';
    }
}
