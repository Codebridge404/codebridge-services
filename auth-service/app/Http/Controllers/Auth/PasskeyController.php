<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\User\UserResource;
use App\Models\Auth\PasskeyCredential;
use App\Models\Auth\User;
use App\Models\Security\ApiClient;
use App\Services\DeviceSessionService;
use App\Services\JwtService;
use App\Services\PasskeyChallengeStore;
use App\Services\PasskeyService;
use App\Services\SharedSecurityStateService;
use App\Services\UserAuthorizationService;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PasskeyController extends Controller
{
    public function __construct(
        protected PasskeyService $passkeyService,
        protected JwtService $jwtService
    ) {}

    /**
     * Generate options for registering a new passkey.
     * POST /api/v1/auth/passkeys/registration/options
     */
    public function registrationOptions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $sessionId = $this->passkeyService->resolveSessionId($request, $user);

        // Enforce recent reauthentication with token bound to this session
        $grantToken = (string) ($request->input('grant_token') ?? $request->header('X-Grant-Token') ?? $request->header('X-Reauth-Token') ?? '');

        if (empty($grantToken)) {
            return response()->json([
                'status' => 'error',
                'code' => 'REAUTHENTICATION_REQUIRED',
                'message' => 'Recent reauthentication grant token is required before registering a new passkey.',
            ], 403);
        }

        if (! $this->passkeyService->consumeReauthGrantToken($user, $sessionId, $grantToken, 'passkey_enrollment')) {
            return response()->json([
                'status' => 'error',
                'code' => 'REAUTHENTICATION_REQUIRED',
                'message' => 'Invalid, expired, wrong-purpose, or already consumed reauthentication grant token.',
            ], 403);
        }

        $options = $this->passkeyService->generateRegistrationOptions($user, $sessionId);

        return response()->json([
            'status' => 'success',
            'data' => $options,
            'message' => 'Passkey registration options generated successfully.',
        ]);
    }

    /**
     * Verify and complete passkey registration.
     * POST /api/v1/auth/passkeys/registration/verify
     */
    public function registrationVerify(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $this->validatePasskeyResponse($request, PasskeyChallengeStore::REGISTRATION, [
            'challenge_id' => 'required|string',
            'name' => 'nullable|string|max:100',
            'id' => 'nullable|string',
            'response' => 'nullable|array',
            'response.clientDataJSON' => 'required_with:response|string',
            'response.attestationObject' => 'required_with:response|string',
            'credential' => 'nullable|array',
            'credential.id' => 'nullable|string',
            'credential.response' => 'nullable|array',
            'credential.response.clientDataJSON' => 'nullable|string',
            'credential.response.attestationObject' => 'nullable|string',
        ]);

        try {
            $origin = $request->header('Origin') ?? '';
            $sessionId = $this->passkeyService->resolveSessionId($request, $user);
            $credential = $this->passkeyService->verifyRegistration($user, $validated, $origin, $sessionId);

            // Clean up any lingering reauth state for this session
            $this->passkeyService->consumeReauthGrant($user, 'passkey_enrollment', $sessionId);

            return response()->json([
                'status' => 'success',
                'data' => [
                    'id' => $credential->id,
                    'credential_id' => $credential->credential_id,
                    'name' => $credential->name,
                    'created_at' => $credential->created_at?->toIso8601String(),
                ],
                'message' => 'Passkey registered successfully.',
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVALID_PAYLOAD',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'REGISTRATION_FAILED',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Generate options for passkey authentication ceremony (login).
     * POST /api/v1/auth/passkeys/authentication/options
     */
    public function authenticationOptions(Request $request): JsonResponse
    {
        $email = $request->input('email');
        $options = $this->passkeyService->generateAuthenticationOptions($email ? (string) $email : null);

        return response()->json([
            'status' => 'success',
            'data' => $options,
            'message' => 'Passkey authentication options generated successfully.',
        ]);
    }

    /**
     * Verify passkey assertion and issue authenticated session tokens.
     * POST /api/v1/auth/passkeys/authentication/verify
     */
    public function authenticationVerify(Request $request): JsonResponse
    {
        $validated = $this->validatePasskeyResponse($request, PasskeyChallengeStore::AUTHENTICATION, [
            'challenge_id' => 'required|string',
            'device_name' => 'nullable|string|max:255',
            'id' => 'nullable|string',
            'response' => 'nullable|array',
            'response.clientDataJSON' => 'required_with:response|string',
            'response.authenticatorData' => 'required_with:response|string',
            'response.signature' => 'required_with:response|string',
            'response.userHandle' => 'nullable|string',
            'credential' => 'nullable|array',
            'credential.id' => 'nullable|string',
            'credential.response' => 'nullable|array',
            'credential.response.clientDataJSON' => 'nullable|string',
            'credential.response.authenticatorData' => 'nullable|string',
            'credential.response.signature' => 'nullable|string',
            'credential.response.userHandle' => 'nullable|string',
        ]);

        try {
            $origin = $request->header('Origin') ?? '';
            $user = $this->passkeyService->verifyAuthentication($validated, $origin);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVALID_PAYLOAD',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTHENTICATION_FAILED',
                'message' => $e->getMessage(),
            ], 401);
        }

        if (isset($user->is_active) && ! (bool) $user->is_active) {
            return response()->json([
                'status' => 'error',
                'code' => 'ACCOUNT_INACTIVE',
                'message' => 'This account is inactive. Please contact your administrator.',
            ], 403);
        }

        if ($user->tenant_id
            && ! UserAuthorizationService::hasPlatformSuperAdminRole($user)
            && SharedSecurityStateService::isTenantSuspended((int) $user->tenant_id)
        ) {
            return response()->json([
                'status' => 'error',
                'code' => 'TENANT_SUSPENDED',
                'message' => 'Your organization account is currently suspended. Please contact your administrator.',
            ], 403);
        }

        // Resolve ApiClient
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
                    'uuid' => (string) Str::uuid(),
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

        $sessionBundle = app(DeviceSessionService::class)->createAuthenticatedSession(
            user: $user,
            client: $client,
            request: $request,
            tenantId: $user->tenant_id,
            permissions: $sessionPermissions,
            amr: ['passkey', 'user_verified'],
            createPat: false
        );

        $userSession = $sessionBundle['session'];
        $jwtToken = $sessionBundle['access_token'];
        $refreshToken = $sessionBundle['refresh_token'];
        $deviceCookie = $sessionBundle['cookie'];

        if ($user->tenant_id) {
            $tenant = DB::table('tenants')->where('id', $user->tenant_id)->first();
            if ($tenant) {
                $user->tenant_name = $tenant->name;
                $user->company_name = $tenant->name;
            }
        }

        $response = response()->json([
            'status' => 'success',
            'message' => 'Passkey authentication successful.',
            'access_token' => $jwtToken,
            'refresh_token' => $refreshToken,
            'session_id' => $userSession->uuid,
            'session_uuid' => $userSession->uuid,
            'device_id' => $sessionBundle['device']->uuid,
            'token_type' => 'Bearer',
            'expires_in' => $this->jwtService->getTtlSeconds(),
            'user' => new UserResource($user),
        ], 200, [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);

        if ($deviceCookie) {
            $response->withCookie($deviceCookie);
        }
        if (! empty($sessionBundle['refresh_cookie'])) {
            $response->withCookie($sessionBundle['refresh_cookie']);
        }

        return $response;
    }

    private function validatePasskeyResponse(Request $request, string $prefix, array $rules): array
    {
        try {
            return $request->validate($rules);
        } catch (ValidationException $exception) {
            // A malformed submission with a valid ID is still a verification attempt.
            $id = $request->input('challenge_id');
            if (is_string($id)) {
                app(PasskeyChallengeStore::class)->consume($prefix, $id);
            }

            throw $exception;
        }
    }

    /**
     * List registered passkeys for caller (display metadata only, no private keys).
     * GET /api/v1/auth/passkeys
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $passkeys = PasskeyCredential::where('user_id', $user->id)
            ->active()
            ->orderBy('created_at', 'desc')
            ->get(['id', 'credential_id', 'name', 'backup_eligible', 'backup_state', 'last_used_at', 'created_at']);

        return response()->json([
            'status' => 'success',
            'data' => $passkeys,
            'total' => $passkeys->count(),
            'message' => 'Passkeys retrieved successfully.',
        ]);
    }

    /**
     * Rename a passkey label.
     * PATCH /api/v1/auth/passkeys/{credential}
     */
    public function update(Request $request, string $credential): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:100',
        ]);

        $passkey = PasskeyCredential::where('user_id', $user->id)
            ->where(function ($q) use ($credential) {
                if (is_numeric($credential)) {
                    $q->where('id', (int) $credential);
                } else {
                    $q->where('credential_id', $credential);
                }
            })
            ->active()
            ->first();

        if (! $passkey) {
            return response()->json([
                'status' => 'error',
                'code' => 'NOT_FOUND',
                'message' => 'Passkey credential not found.',
            ], 404);
        }

        $passkey->update(['name' => trim($validated['name'])]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $passkey->id,
                'credential_id' => $passkey->credential_id,
                'name' => $passkey->name,
            ],
            'message' => 'Passkey name updated successfully.',
        ]);
    }

    /**
     * Revoke / Delete a passkey.
     * DELETE /api/v1/auth/passkeys/{credential}
     */
    public function destroy(Request $request, string $credential): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $sessionId = $this->passkeyService->resolveSessionId($request, $user);

        // Deletion of credentials requires recent reauthentication token bound to session
        $grantToken = (string) ($request->input('grant_token') ?? $request->header('X-Grant-Token') ?? $request->header('X-Reauth-Token') ?? '');

        if (empty($grantToken) || ! $this->passkeyService->consumeReauthGrantToken($user, $sessionId, $grantToken, 'credential_management')) {
            return response()->json([
                'status' => 'error',
                'code' => 'REAUTHENTICATION_REQUIRED',
                'message' => 'Recent reauthentication grant token is required before deleting a passkey.',
            ], 403);
        }

        $passkey = PasskeyCredential::where('user_id', $user->id)
            ->where(function ($q) use ($credential) {
                if (is_numeric($credential)) {
                    $q->where('id', (int) $credential);
                } else {
                    $q->where('credential_id', $credential);
                }
            })
            ->active()
            ->first();

        if (! $passkey) {
            return response()->json([
                'status' => 'error',
                'code' => 'NOT_FOUND',
                'message' => 'Passkey credential not found.',
            ], 404);
        }

        // Safe recovery path enforcement: ensure user still has another login factor (password or another active passkey)
        $remainingPasskeys = PasskeyCredential::where('user_id', $user->id)
            ->where('id', '!=', $passkey->id)
            ->active()
            ->count();

        $hasPassword = ! empty($user->password)
            && $user->password !== '!nopassword!'
            && ! str_starts_with((string) $user->password, '!disabled!');

        if (! $hasPassword && $remainingPasskeys === 0) {
            return response()->json([
                'status' => 'error',
                'code' => 'LAST_CREDENTIAL_CANNOT_BE_REMOVED',
                'message' => 'Cannot remove your last remaining authentication credential. Please set a password or enroll another passkey first.',
            ], 422);
        }

        $passkey->update(['revoked_at' => now()]);
        $this->passkeyService->consumeReauthGrant($user, 'credential_management');

        return response()->json([
            'status' => 'success',
            'message' => 'Passkey revoked successfully.',
        ]);
    }

    /**
     * Revoke all active passkeys for the authenticated user (e.g. Passkeys Off switch).
     * DELETE /api/v1/auth/passkeys
     */
    public function destroyAll(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $sessionId = $this->passkeyService->resolveSessionId($request, $user);

        $grantToken = (string) ($request->input('grant_token') ?? $request->header('X-Grant-Token') ?? $request->header('X-Reauth-Token') ?? '');

        if (empty($grantToken) || ! $this->passkeyService->consumeReauthGrantToken($user, $sessionId, $grantToken, 'credential_management')) {
            return response()->json([
                'status' => 'error',
                'code' => 'REAUTHENTICATION_REQUIRED',
                'message' => 'Recent reauthentication grant token is required before revoking all passkeys.',
            ], 403);
        }

        $hasPassword = ! empty($user->password)
            && $user->password !== '!nopassword!'
            && ! str_starts_with((string) $user->password, '!disabled!');

        if (! $hasPassword) {
            return response()->json([
                'status' => 'error',
                'code' => 'LAST_CREDENTIAL_CANNOT_BE_REMOVED',
                'message' => 'Cannot revoke all passkeys without a password configured.',
            ], 422);
        }

        $revokedCount = PasskeyCredential::where('user_id', $user->id)
            ->active()
            ->update(['revoked_at' => now()]);

        $this->passkeyService->consumeReauthGrant($user, 'credential_management');

        return response()->json([
            'status' => 'success',
            'revoked_count' => $revokedCount,
            'message' => 'All passkeys revoked successfully.',
        ]);
    }

    /**
     * Request options for step-up reauthentication.
     * POST /api/v1/auth/reauthenticate/options
     */
    public function reauthOptions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $purpose = $request->input('purpose', 'security_action');
        $passkeyOptions = $this->passkeyService->generateAuthenticationOptions($user->email);

        return response()->json([
            'status' => 'success',
            'data' => [
                'purpose' => $purpose,
                'supported_methods' => ['password', 'passkey'],
                'passkey_options' => $passkeyOptions['options'],
                'challenge_id' => $passkeyOptions['challenge_id'],
            ],
            'message' => 'Reauthentication options generated.',
        ]);
    }

    /**
     * Verify reauthentication via password or passkey and issue short-lived step-up grant.
     * POST /api/v1/auth/reauthenticate/verify
     */
    #[OpenApiResponse(status: 429, description: 'Limited to 5 verification attempts per account per 15 minutes and 30 per IP per minute.', type: 'array{status: string, code: string, message: string, retry_after_seconds: int, request_id: string}')]
    public function reauthVerify(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $purpose = $request->input('purpose', 'security_action');

        // 1. Password verification path
        if ($request->filled('password')) {
            if (! Hash::check((string) $request->input('password'), $user->password)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'INVALID_CREDENTIALS',
                    'message' => 'The provided password is incorrect.',
                ], 422);
            }

            $sessionId = $this->passkeyService->resolveSessionId($request, $user);
            $grantToken = $this->passkeyService->createReauthGrant($user, $sessionId, $purpose, 600);

            return response()->json([
                'status' => 'success',
                'data' => [
                    'purpose' => $purpose,
                    'grant_token' => $grantToken,
                    'expires_in' => 600,
                ],
                'message' => 'Reauthentication verified successfully.',
            ]);
        }

        // 2. Passkey assertion verification path
        if ($request->filled('challenge_id')) {
            try {
                $origin = $request->header('Origin') ?? '';
                $authUser = $this->passkeyService->verifyAuthentication($request->all(), $origin);

                if ((int) $authUser->id !== (int) $user->id) {
                    return response()->json([
                        'status' => 'error',
                        'code' => 'USER_MISMATCH',
                        'message' => 'Passkey assertion did not match the authenticated account.',
                    ], 403);
                }

                $sessionId = $this->passkeyService->resolveSessionId($request, $user);
                $grantToken = $this->passkeyService->createReauthGrant($user, $sessionId, $purpose, 600);

                return response()->json([
                    'status' => 'success',
                    'data' => [
                        'purpose' => $purpose,
                        'grant_token' => $grantToken,
                        'expires_in' => 600,
                    ],
                    'message' => 'Reauthentication verified successfully via passkey.',
                ]);
            } catch (\Throwable $e) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'REAUTHENTICATION_FAILED',
                    'message' => $e->getMessage(),
                ], 401);
            }
        }

        return response()->json([
            'status' => 'error',
            'code' => 'METHOD_REQUIRED',
            'message' => 'Password or valid passkey assertion required for reauthentication.',
        ], 422);
    }

    /**
     * Android Digital Asset Links (Public).
     * GET /.well-known/assetlinks.json
     *
     * @unauthenticated
     */
    public function assetLinks(): JsonResponse
    {
        $androidConfig = config('webauthn.android', []);
        $fingerprints = $androidConfig['cert_fingerprints'] ?? [];

        return response()->json([
            [
                'relation' => [
                    'delegate_permission/common.handle_all_urls',
                    'delegate_permission/common.get_login_creds',
                ],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => $androidConfig['package_name'] ?? 'com.codebridge.pos',
                    'sha256_cert_fingerprints' => array_values($fingerprints),
                ],
            ],
        ], 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Local-only Passkey interactive test harness page.
     *
     * @unauthenticated
     */
    public function testPage(): BinaryFileResponse
    {
        abort_unless(app()->environment('local'), 404);

        return response()->file(resource_path('passkey-test.html'));
    }

    /**
     * Apple Universal Links & WebCredentials (Public).
     * GET /.well-known/apple-app-site-association
     *
     * @unauthenticated
     */
    public function appleAppSiteAssociation(): JsonResponse
    {
        $appleConfig = config('webauthn.apple', []);
        $apps = $appleConfig['apps'] ?? [];

        return response()->json([
            'webcredentials' => [
                'apps' => array_values($apps),
            ],
        ], 200, ['Content-Type' => 'application/json']);
    }
}
