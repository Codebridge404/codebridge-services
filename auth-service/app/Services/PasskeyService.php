<?php

namespace App\Services;

use App\Models\Auth\PasskeyCredential;
use App\Models\Auth\User;
use App\Models\Auth\UserSession;
use App\Services\Concerns\HandlesAtomicCache;
use CBOR\Decoder;
use CBOR\Normalizable;
use CBOR\StringStream;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Serializer\Serializer;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Enterprise WebAuthn Level 3 Passkey Authentication & Registration Service.
 * Implements FIDO2 Passkeys for Web Admin, Android Credential Manager, and iOS AuthenticationServices.
 */
class PasskeyService
{
    use HandlesAtomicCache;

    protected Serializer $serializer;

    protected AuthenticatorAttestationResponseValidator $attestationValidator;

    protected AuthenticatorAssertionResponseValidator $assertionValidator;

    public function __construct(private readonly PasskeyChallengeStore $challenges)
    {
        $asm = AttestationStatementSupportManager::create();
        $asm->add(NoneAttestationStatementSupport::create());

        $serializerFactory = new WebauthnSerializerFactory($asm);
        $this->serializer = $serializerFactory->create();

        $ceremonyFactory = new CeremonyStepManagerFactory;
        $this->attestationValidator = AuthenticatorAttestationResponseValidator::create(
            $ceremonyFactory->creationCeremony()
        );
        $this->assertionValidator = AuthenticatorAssertionResponseValidator::create(
            $ceremonyFactory->requestCeremony()
        );
    }

    /**
     * Resolve the effective RP ID for the current request's verified allowed Origin.
     */
    public function resolveRpId(?string $origin = null): string
    {
        $configuredRpId = (string) config('webauthn.rp.id', 'localhost');
        $origin ??= app()->bound('request') ? request()->header('Origin') : null;

        if (is_string($origin) && $origin !== '') {
            $allowed = array_map(
                fn ($o) => rtrim(strtolower(trim((string) $o)), '/'),
                config('webauthn.allowed_origins', [])
            );
            $normalizedOrigin = rtrim(strtolower(trim($origin)), '/');

            if (in_array($normalizedOrigin, $allowed, true)) {
                $originHost = parse_url($normalizedOrigin, PHP_URL_HOST);
                if (is_string($originHost) && $originHost !== '') {
                    $rpLower = strtolower($configuredRpId);
                    $hostLower = strtolower($originHost);
                    if ($hostLower === $rpLower || str_ends_with($hostLower, '.'.$rpLower)) {
                        return $configuredRpId;
                    }

                    return $hostLower;
                }
            }
        }

        return $configuredRpId;
    }

    /**
     * Generate WebAuthn passkey registration options for an authenticated user.
     */
    public function generateRegistrationOptions(User $user, string $sessionId): array
    {
        if ($sessionId === '') {
            throw new \InvalidArgumentException('An authenticated session is required for passkey registration.');
        }

        $rpId = $this->resolveRpId();
        $rpName = config('webauthn.rp.name', 'CodeBridges SmartPOS');

        $rpEntity = PublicKeyCredentialRpEntity::create(
            name: $rpName,
            id: $rpId
        );

        $userHandle = (string) ($user->uuid ?? $user->id);
        $userEntity = PublicKeyCredentialUserEntity::create(
            name: $user->email,
            id: $userHandle,
            displayName: $user->name ?? $user->email
        );

        $challenge = random_bytes(config('webauthn.challenge_length', 32));
        $encodedChallenge = rtrim(strtr(base64_encode($challenge), '+/', '-_'), '=');

        $pubKeyCredParams = [
            PublicKeyCredentialParameters::create('public-key', -7),   // ES256
            PublicKeyCredentialParameters::create('public-key', -257), // RS256
            PublicKeyCredentialParameters::create('public-key', -8),   // Ed25519
        ];

        // Exclude user's existing credentials to prevent duplicate enrollments on same device
        $excludeCredentials = [];
        $existing = PasskeyCredential::where('user_id', $user->id)->active()->get();
        foreach ($existing as $cred) {
            $excludeCredentials[] = [
                'type' => 'public-key',
                'id' => $cred->credential_id,
                'transports' => $cred->transports ?? [],
            ];
        }

        // Authenticator selection: require user verification (biometric / PIN)
        $authenticatorSelection = AuthenticatorSelectionCriteria::create(
            userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED
        );

        $timeout = config('webauthn.timeout', 60000);

        $creationOptions = PublicKeyCredentialCreationOptions::create(
            rp: $rpEntity,
            user: $userEntity,
            challenge: $challenge,
            pubKeyCredParams: $pubKeyCredParams,
            authenticatorSelection: $authenticatorSelection,
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: [],
            timeout: $timeout
        );

        $challengeId = $this->challenges->issue(PasskeyChallengeStore::REGISTRATION, [
            'rp_id' => $rpId,
            'origin' => request()->header('Origin'),
            'user_id' => $user->id,
            'session_id' => $sessionId,
            'challenge' => $encodedChallenge,
            'user_handle' => $userHandle,
            'reauth_authorized' => true,
            'created_at' => now()->timestamp,
        ]);

        return [
            'challenge_id' => $challengeId,
            'options' => [
                'rp' => [
                    'name' => $rpName,
                    'id' => $rpId,
                ],
                'user' => [
                    'id' => rtrim(strtr(base64_encode($userHandle), '+/', '-_'), '='),
                    'name' => $user->email,
                    'displayName' => $user->name ?? $user->email,
                ],
                'challenge' => $encodedChallenge,
                'pubKeyCredParams' => [
                    ['type' => 'public-key', 'alg' => -7],   // ES256
                    ['type' => 'public-key', 'alg' => -257], // RS256
                    ['type' => 'public-key', 'alg' => -8],   // Ed25519
                ],
                'authenticatorSelection' => [
                    'userVerification' => 'required',
                    'residentKey' => 'preferred',
                    'requireResidentKey' => false,
                ],
                'timeout' => $timeout,
                'attestation' => 'none',
                'excludeCredentials' => $excludeCredentials,
            ],
        ];
    }

    /**
     * Verify WebAuthn attestation response and store the new passkey credential.
     */
    public function verifyRegistration(User $user, array $data, string $origin, string $sessionId): PasskeyCredential
    {
        $challengeId = $data['challenge_id'] ?? null;
        if (! $challengeId) {
            throw new \InvalidArgumentException('Challenge ID is required for registration verification.');
        }

        // Atomically consume registration challenge to prevent replay
        $saved = $this->challenges->consume(PasskeyChallengeStore::REGISTRATION, $challengeId);
        if (! $saved || (int) $saved['user_id'] !== (int) $user->id) {
            throw new \RuntimeException('Registration challenge is invalid, expired, or bound to another account.');
        }

        if ($sessionId === '' || empty($saved['session_id']) || ! hash_equals($saved['session_id'], $sessionId)) {
            throw new \RuntimeException('Registration challenge is bound to another session.');
        }

        if (empty($saved['reauth_authorized'])) {
            throw new \RuntimeException('Registration challenge was not authorized by reauthentication.');
        }

        $credentialPayload = $data['credential'] ?? $data;
        $credentialId = $credentialPayload['id'] ?? null;
        $response = $credentialPayload['response'] ?? null;

        if (! $credentialId || ! $response || ! isset($response['clientDataJSON'], $response['attestationObject'])) {
            throw new \InvalidArgumentException('Malformed passkey registration response.');
        }

        // Validate clientDataJSON
        $clientDataJson = base64_decode(strtr($response['clientDataJSON'], '-_', '+/'));
        $clientData = json_decode($clientDataJson, true);

        if (! is_array($clientData) || ($clientData['type'] ?? '') !== 'webauthn.create') {
            throw new \RuntimeException('Invalid WebAuthn ceremony type in clientDataJSON.');
        }

        // Validate challenge
        $receivedChallenge = rtrim(strtr($clientData['challenge'] ?? '', '+/', '-_'), '=');
        if (! hash_equals($saved['challenge'], $receivedChallenge)) {
            throw new \RuntimeException('WebAuthn challenge mismatch.');
        }

        // Validate origin
        $this->validateAllowedOrigin($clientData['origin'] ?? '', $origin, $saved);

        // Check duplicate credential ID across all accounts
        if (PasskeyCredential::where('credential_id', $credentialId)->active()->exists()) {
            throw new \RuntimeException('Passkey credential already registered in the system.');
        }

        // Parse and extract public key and authenticator data from attestationObject
        $attestationRaw = base64_decode(strtr($response['attestationObject'], '-_', '+/'));
        $attestationDecoded = $this->decodeCbor($attestationRaw);

        $authData = $attestationDecoded['authData'] ?? null;
        if (! $authData) {
            throw new \RuntimeException('Missing authData in attestationObject.');
        }

        $authDataBytes = is_string($authData) ? $authData : (string) $authData;
        if (strlen($authDataBytes) < 37) {
            throw new \RuntimeException('Malformed authenticator data payload.');
        }

        // WebAuthn Level 3 Step 14: Verify that rpIdHash in authData strictly matches the issued RP ID
        $expectedRpId = $saved['rp_id'];
        $expectedRpIdHash = hash('sha256', $expectedRpId, true);
        $authDataRpIdHash = substr($authDataBytes, 0, 32);

        if (! hash_equals($expectedRpIdHash, $authDataRpIdHash)) {
            throw new \RuntimeException('RP ID mismatch in authenticator data during passkey registration.');
        }

        $flags = ord($authDataBytes[32]);
        $up = ($flags & 0x01) !== 0; // User Present
        $uv = ($flags & 0x04) !== 0; // User Verified
        $at = ($flags & 0x40) !== 0; // Attested Credential Data present

        if (! $up) {
            throw new \RuntimeException('User presence flag was not set during registration.');
        }
        if (! $uv) {
            throw new \RuntimeException('User verification (biometric or PIN) is strictly required.');
        }
        if (! $at) {
            throw new \RuntimeException('Attested credential data missing from authenticator.');
        }

        // Parse attested credential data: AAGUID (16 bytes) + Credential ID Length (2 bytes) + Credential ID + COSE Key
        $aaguid = bin2hex(substr($authDataBytes, 37, 16));
        $credIdLen = unpack('n', substr($authDataBytes, 53, 2))[1];
        $extractedCredId = substr($authDataBytes, 55, $credIdLen);
        $encodedExtractedId = rtrim(strtr(base64_encode($extractedCredId), '+/', '-_'), '=');

        if (! hash_equals($credentialId, $encodedExtractedId)) {
            throw new \RuntimeException('Credential ID does not match authenticator data payload.');
        }

        // Extract COSE public key bytes
        $coseKeyBytes = substr($authDataBytes, 55 + $credIdLen);
        $encodedPublicKey = rtrim(strtr(base64_encode($coseKeyBytes), '+/', '-_'), '=');

        // Strictly validate that public key algorithm is supported before persisting
        $this->validateCosePublicKeyStructure($coseKeyBytes);

        $name = ! empty($data['name']) ? trim($data['name']) : 'Passkey '.now()->format('Y-m-d H:i');

        return PasskeyCredential::create([
            'user_id' => $user->id,
            'credential_id' => $credentialId,
            'user_handle' => $saved['user_handle'],
            'public_key' => $encodedPublicKey,
            'sign_count' => 0,
            'backup_eligible' => ($flags & 0x08) !== 0,
            'backup_state' => ($flags & 0x10) !== 0,
            'aaguid' => $aaguid,
            'transports' => $response['transports'] ?? ($credentialPayload['transports'] ?? []),
            'attestation_type' => 'none',
            'name' => $name,
            'last_used_at' => now(),
        ]);
    }

    /**
     * Generate WebAuthn authentication options for discoverable or identified login.
     */
    public function generateAuthenticationOptions(?string $email = null): array
    {
        $rpId = $this->resolveRpId();
        $challenge = random_bytes(config('webauthn.challenge_length', 32));
        $encodedChallenge = rtrim(strtr(base64_encode($challenge), '+/', '-_'), '=');

        $allowCredentials = [];
        $userId = null;

        if ($email !== null) {
            $user = User::where('email', strtolower(trim($email)))->first();
            if ($user) {
                $userId = $user->id;
                $credentials = PasskeyCredential::where('user_id', $user->id)->active()->get();
                foreach ($credentials as $cred) {
                    $allowCredentials[] = [
                        'type' => 'public-key',
                        'id' => $cred->credential_id,
                        'transports' => $cred->transports ?? [],
                    ];
                }
            }
        }

        $challengeId = $this->challenges->issue(PasskeyChallengeStore::AUTHENTICATION, [
            'rp_id' => $rpId,
            'origin' => request()->header('Origin'),
            'challenge' => $encodedChallenge,
            'user_id' => $userId,
            'identified' => $email !== null,
            'allowed_credential_ids' => array_column($allowCredentials, 'id'),
            'created_at' => now()->timestamp,
        ]);

        return [
            'challenge_id' => $challengeId,
            'options' => [
                'challenge' => $encodedChallenge,
                'rpId' => $rpId,
                'timeout' => config('webauthn.timeout', 60000),
                'userVerification' => 'required',
                'allowCredentials' => $allowCredentials,
            ],
        ];
    }

    /**
     * Verify WebAuthn assertion and return authenticated User.
     */
    public function verifyAuthentication(array $data, string $origin): User
    {
        $challengeId = $data['challenge_id'] ?? null;
        if (! $challengeId) {
            throw new \InvalidArgumentException('Challenge ID is required for authentication verification.');
        }

        // Atomically consume authentication challenge to prevent replay
        $saved = $this->challenges->consume(PasskeyChallengeStore::AUTHENTICATION, $challengeId);
        if (! $saved) {
            throw new \RuntimeException('Authentication challenge is invalid or has expired.');
        }

        $credentialPayload = $data['credential'] ?? $data;
        $credentialId = $credentialPayload['id'] ?? null;
        $response = $credentialPayload['response'] ?? null;

        if (! $credentialId || ! $response || ! isset($response['clientDataJSON'], $response['authenticatorData'], $response['signature'])) {
            throw new \InvalidArgumentException('Malformed passkey authentication response.');
        }

        // Find registered credential
        $passkey = PasskeyCredential::where('credential_id', $credentialId)->active()->first();
        if (! $passkey) {
            throw new \RuntimeException('Unrecognized or revoked passkey credential.');
        }

        // Enforce the account and credential restrictions captured at ceremony creation.
        $expectedUserId = $saved['user_id'] ?? null;
        $allowedCredentialIds = $saved['allowed_credential_ids'] ?? [];
        if (($expectedUserId !== null && (int) $passkey->user_id !== (int) $expectedUserId)
            || (! empty($saved['identified']) && ($expectedUserId === null || ! in_array($credentialId, $allowedCredentialIds, true)))
            || ($allowedCredentialIds !== [] && ! in_array($credentialId, $allowedCredentialIds, true))) {
            throw new \RuntimeException('Passkey credential does not match the authentication challenge.');
        }

        // Browser user handles are base64url-encoded; compare the decoded opaque handle.
        $userHandle = $response['userHandle'] ?? null;
        if ($userHandle !== null) {
            $decodedHandle = is_string($userHandle) ? base64_decode(strtr($userHandle, '-_', '+/'), true) : false;
            if ($decodedHandle === false || ! hash_equals($passkey->user_handle, $decodedHandle)) {
                throw new \RuntimeException('Passkey user handle does not match the registered account.');
            }
        }

        $user = $passkey->user;
        if (! $user || (isset($user->is_active) && ! (bool) $user->is_active)) {
            throw new \RuntimeException('User account associated with this passkey is inactive or not found.');
        }

        // Validate clientDataJSON
        $clientDataJson = base64_decode(strtr($response['clientDataJSON'], '-_', '+/'));
        $clientData = json_decode($clientDataJson, true);

        if (! is_array($clientData) || ($clientData['type'] ?? '') !== 'webauthn.get') {
            throw new \RuntimeException('Invalid WebAuthn ceremony type in clientDataJSON.');
        }

        // Validate challenge
        $receivedChallenge = rtrim(strtr($clientData['challenge'] ?? '', '+/', '-_'), '=');
        if (! hash_equals($saved['challenge'], $receivedChallenge)) {
            throw new \RuntimeException('WebAuthn challenge mismatch.');
        }

        // Validate origin
        $this->validateAllowedOrigin($clientData['origin'] ?? '', $origin, $saved);

        // Verify authenticatorData
        $authDataBytes = base64_decode(strtr($response['authenticatorData'], '-_', '+/'));
        if (strlen($authDataBytes) < 37) {
            throw new \RuntimeException('Malformed authenticator data payload.');
        }
        $flags = ord($authDataBytes[32]);
        $up = ($flags & 0x01) !== 0; // User Present
        $uv = ($flags & 0x04) !== 0; // User Verified

        if (! $up) {
            throw new \RuntimeException('User presence flag missing during authentication.');
        }
        if (! $uv) {
            throw new \RuntimeException('User verification (biometric or PIN) is required.');
        }

        // Verify RP ID hash strictly matches issued RP ID
        $expectedRpId = $saved['rp_id'];
        $expectedRpIdHash = hash('sha256', $expectedRpId, true);
        $authDataRpIdHash = substr($authDataBytes, 0, 32);

        if (! hash_equals($expectedRpIdHash, $authDataRpIdHash)) {
            throw new \RuntimeException('RP ID mismatch in authenticator data.');
        }

        // Verify cryptographic assertion signature
        $clientDataHash = hash('sha256', $clientDataJson, true);
        $signedData = $authDataBytes.$clientDataHash;
        $signature = base64_decode(strtr($response['signature'], '-_', '+/'));
        $coseKeyBytes = base64_decode(strtr($passkey->public_key, '-_', '+/'));

        $verified = $this->verifySignatureWithCoseKey($signedData, $signature, $coseKeyBytes);
        if (! $verified) {
            throw new \RuntimeException('Cryptographic assertion signature verification failed.');
        }

        // Signature counter validation & cloned authenticator detection (WebAuthn Level 3)
        $counter = unpack('N', substr($authDataBytes, 33, 4))[1];
        if ($counter > 0 && $passkey->sign_count > 0 && $counter <= $passkey->sign_count) {
            $passkey->update(['revoked_at' => now()]);
            Log::emergency("Cloned passkey authenticator detected for user {$user->id}, credential {$passkey->id}. Revoking credential immediately.", [
                'user_id' => $user->id,
                'credential_id' => $passkey->credential_id,
                'stored_counter' => $passkey->sign_count,
                'received_counter' => $counter,
            ]);
            throw new \RuntimeException('Cloned passkey authenticator detected. Credential has been revoked for security.');
        }

        if ($counter > $passkey->sign_count) {
            $passkey->sign_count = $counter;
        }
        $passkey->last_used_at = now();
        $passkey->save();

        return $user;
    }

    /**
     * Resolve unique session identifier from the incoming request.
     * Enforces strict session binding: authenticated session objects and bearer tokens take precedence
     * over caller-supplied client headers to prevent session grant hijacking.
     */
    public function resolveSessionId(Request $request, ?User $user = null): string
    {
        $user = $user ?? $request->user();

        // 1. Explicit UserSession from AuthenticateJwt middleware (enterprise JWT session)
        if ($userSession = $request->attributes->get('user_session')) {
            if ($userSession instanceof UserSession && ! empty($userSession->uuid)) {
                return 'sid:'.$userSession->uuid;
            }
        }

        // 2. Sanctum PersonalAccessToken bound to authenticated user
        if ($user && method_exists($user, 'currentAccessToken') && ($pat = $user->currentAccessToken())) {
            if (! empty($pat->id)) {
                return 'pat:'.$pat->id;
            }
            if (! empty($pat->token)) {
                return 'pat_hash:'.hash('sha256', (string) $pat->token);
            }
        }

        // 3. Bearer token from header
        $bearer = $request->bearerToken();
        if ($bearer) {
            return 'bearer:'.hash('sha256', $bearer);
        }

        // 4. Standard authenticated web session
        if ($request->hasSession() && $request->session()->isStarted() && Auth::guard('web')->check()) {
            return 'sess:'.$request->session()->getId();
        }

        // 5. Explicit session header (only trusted when no authenticated session or bearer is present)
        if ($sessionHeader = $request->header('X-Session-Id')) {
            return (string) $sessionHeader;
        }

        // 6. Test session attribute
        if ($testSession = $request->attributes->get('test_session_id')) {
            return 'test:'.$testSession;
        }

        return 'user_default:'.($user?->id ?? 'guest');
    }

    /**
     * Issue a short-lived step-up reauthentication grant (10 minutes) bound to user and session.
     */
    public function createReauthGrant(User $user, ?string $sessionIdOrPurpose = null, string $purpose = 'security_action', int $ttlSeconds = 600): string
    {
        $knownPurposes = ['security_action', 'passkey_enrollment', 'credential_management', 'change_payment_details'];
        if ($sessionIdOrPurpose !== null && in_array($sessionIdOrPurpose, $knownPurposes, true) && $purpose === 'security_action') {
            $purpose = $sessionIdOrPurpose;
            $sessionId = 'user_default:'.$user->id;
        } else {
            $sessionId = $sessionIdOrPurpose ?: ('user_default:'.$user->id);
        }

        $token = Str::random(40);
        $grantData = [
            'user_id' => $user->id,
            'session_id' => $sessionId,
            'purpose' => $purpose,
            'token' => $token,
            'granted_at' => now()->timestamp,
            'expires_at' => now()->addSeconds($ttlSeconds)->timestamp,
        ];

        // Store by grant token for atomic validation and consumption
        Cache::put("auth:reauth_grant:token:{$token}", $grantData, now()->addSeconds($ttlSeconds));

        // Index active grant by user, session and purpose
        Cache::put("auth:reauth_grant:session:{$user->id}:{$sessionId}:{$purpose}", $token, now()->addSeconds($ttlSeconds));

        // Backwards compatibility for user-level lookup
        Cache::put("auth:reauth_grant:{$user->id}:{$purpose}", $grantData, now()->addSeconds($ttlSeconds));

        return $token;
    }

    /**
     * Atomically consume and validate a step-up grant token bound to user and session.
     */
    public function consumeReauthGrantToken(User $user, string $sessionId, string $grantToken, string $purpose = 'security_action'): bool
    {
        $cacheKey = "auth:reauth_grant:token:{$grantToken}";
        $data = Cache::get($cacheKey);

        if (! $data || ! is_array($data)) {
            return false;
        }

        // Validate user binding
        if ((int) ($data['user_id'] ?? 0) !== (int) $user->id) {
            return false;
        }

        // Validate session binding (Session A cannot authorize Session B)
        if (($data['session_id'] ?? '') !== $sessionId) {
            return false;
        }

        // Validate purpose
        if (($data['purpose'] ?? '') !== $purpose) {
            return false;
        }

        // Validate expiration
        if (($data['expires_at'] ?? 0) < now()->timestamp) {
            Cache::forget($cacheKey);

            return false;
        }

        // Atomically consume (delete) the grant token now that it has been matched to this session
        $consumed = $this->atomicCachePull($cacheKey);
        if (! $consumed) {
            return false;
        }

        // Clean up session and user lookup indices
        Cache::forget("auth:reauth_grant:session:{$user->id}:{$sessionId}:{$purpose}");
        Cache::forget("auth:reauth_grant:{$user->id}:{$purpose}");

        return true;
    }

    /**
     * Check if user has an active, valid step-up grant for a specific sensitive purpose.
     */
    public function hasRecentReauth(User $user, string $purpose = 'security_action', ?string $sessionId = null): bool
    {
        if ($sessionId !== null) {
            return Cache::has("auth:reauth_grant:session:{$user->id}:{$sessionId}:{$purpose}");
        }

        return Cache::has("auth:reauth_grant:{$user->id}:{$purpose}");
    }

    /**
     * Consume step-up grant after sensitive operation.
     */
    public function consumeReauthGrant(User $user, string $purpose = 'security_action', ?string $sessionId = null): void
    {
        if ($sessionId !== null) {
            $token = Cache::get("auth:reauth_grant:session:{$user->id}:{$sessionId}:{$purpose}");
            if ($token) {
                Cache::forget("auth:reauth_grant:token:{$token}");
            }
            Cache::forget("auth:reauth_grant:session:{$user->id}:{$sessionId}:{$purpose}");
        }

        Cache::forget("auth:reauth_grant:{$user->id}:{$purpose}");
    }

    private function decodeCbor(string $bytes): mixed
    {
        $decoded = Decoder::create()->decode(new StringStream($bytes));

        if (! $decoded instanceof Normalizable) {
            throw new \RuntimeException('Decoded CBOR object does not support normalization.');
        }

        return $decoded->normalize();
    }

    /**
     * Strictly validate COSE public key structure and algorithms.
     */
    public function validateCosePublicKeyStructure(string $coseBytes): array
    {
        try {
            $cose = $this->decodeCbor($coseBytes);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Malformed COSE public key in attestation: '.$e->getMessage());
        }

        if (! is_array($cose)) {
            throw new \InvalidArgumentException('Invalid COSE public key format in attestationObject.');
        }

        $kty = isset($cose[1]) ? (int) $cose[1] : null;  // 2 = EC2, 3 = RSA, 1 = OKP
        $alg = isset($cose[3]) ? (int) $cose[3] : null;  // -7 = ES256, -257 = RS256, -8 = EdDSA

        $supportedAlgorithms = [-7, -257, -8];
        if (! in_array($alg, $supportedAlgorithms, true)) {
            throw new \InvalidArgumentException("Unsupported public key algorithm '{$alg}'. Only ES256 (-7), RS256 (-257), and Ed25519 (-8) are supported.");
        }

        if ($alg === -7) {
            // ES256: kty must be 2 (EC2), crv must be 1 (P-256), x and y must be 32 bytes
            $crv = isset($cose[-1]) ? (int) $cose[-1] : null;
            $x = $cose[-2] ?? '';
            $y = $cose[-3] ?? '';
            if ($kty !== 2 || $crv !== 1 || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new \InvalidArgumentException('Invalid ES256 EC2 public key parameters.');
            }
        } elseif ($alg === -257) {
            // RS256: kty must be 3 (RSA), n and e must be non-empty
            $n = $cose[-1] ?? '';
            $e = $cose[-2] ?? '';
            if ($kty !== 3 || empty($n) || empty($e)) {
                throw new \InvalidArgumentException('Invalid RS256 RSA public key parameters.');
            }
        } elseif ($alg === -8) {
            // Ed25519: kty must be 1 (OKP), crv must be 6 (Ed25519), x must be 32 bytes
            $crv = isset($cose[-1]) ? (int) $cose[-1] : null;
            $x = $cose[-2] ?? '';
            if ($kty !== 1 || $crv !== 6 || strlen($x) !== 32) {
                throw new \InvalidArgumentException('Invalid Ed25519 OKP public key parameters.');
            }
        }

        return $cose;
    }

    /**
     * Validate client origin against allowlist and platform association conventions.
     */
    protected function validateAllowedOrigin(string $clientOrigin, string $requestOrigin, array $saved): void
    {
        // Native clients may omit the HTTP Origin. The signed origin must always be trusted.
        if ($clientOrigin === '' || ($saved['rp_id'] ?? null) !== $this->resolveRpId($clientOrigin)
            || ($requestOrigin !== '' && $clientOrigin !== rtrim($requestOrigin, '/'))
            || (isset($saved['origin']) && $clientOrigin !== rtrim($saved['origin'], '/'))) {
            throw new \RuntimeException('WebAuthn origin does not match the challenge.');
        }

        foreach (config('webauthn.allowed_origins', []) as $allowed) {
            if ($clientOrigin === rtrim($allowed, '/')) {
                return;
            }
        }

        if (str_starts_with($clientOrigin, 'android:apk-key-hash:')) {
            $apkHash = substr($clientOrigin, strlen('android:apk-key-hash:'));
            if (in_array($apkHash, config('webauthn.android_key_hashes', []), true)) {
                return;
            }
        }

        throw new \RuntimeException('WebAuthn origin is not permitted.');
    }

    /**
     * Cryptographically verify signature using COSE key data via OpenSSL or Sodium.
     */
    protected function verifySignatureWithCoseKey(string $signedData, string $signature, string $coseBytes): bool
    {
        try {
            $cose = $this->decodeCbor($coseBytes);

            if (! is_array($cose)) {
                return false;
            }

            $kty = isset($cose[1]) ? (int) $cose[1] : null;  // 2 = EC2, 3 = RSA, 1 = OKP
            $alg = isset($cose[3]) ? (int) $cose[3] : null;  // -7 = ES256, -257 = RS256, -8 = EdDSA

            if ($kty === 2 && $alg === -7) {
                // ES256: curve P-256 (crv = 1), x = -2, y = -3
                $x = $cose[-2] ?? '';
                $y = $cose[-3] ?? '';

                $derPublicKey = $this->ecPointsToDer($x, $y);
                $opensslKey = openssl_pkey_get_public($derPublicKey);

                if (! $opensslKey) {
                    return false;
                }

                $derSignature = $this->rawSignatureToDer($signature);
                $result = openssl_verify($signedData, $derSignature, $opensslKey, OPENSSL_ALGO_SHA256);

                return $result === 1;
            } elseif ($kty === 3 && $alg === -257) {
                // RS256: n = -1, e = -2
                $n = $cose[-1] ?? '';
                $e = $cose[-2] ?? '';

                $rsaPublicKey = $this->rsaComponentsToDer($n, $e);
                $opensslKey = openssl_pkey_get_public($rsaPublicKey);

                if (! $opensslKey) {
                    return false;
                }

                $result = openssl_verify($signedData, $signature, $opensslKey, OPENSSL_ALGO_SHA256);

                return $result === 1;
            } elseif ($kty === 1 && $alg === -8) {
                // Ed25519 (OKP / EdDSA): crv = 6, x = raw 32-byte public key
                $crv = isset($cose[-1]) ? (int) $cose[-1] : null;
                $rawPublicKey = $cose[-2] ?? '';

                if ($crv !== 6 || strlen($rawPublicKey) !== 32) {
                    return false;
                }

                if (function_exists('sodium_crypto_sign_verify_detached')) {
                    return sodium_crypto_sign_verify_detached($signature, $signedData, $rawPublicKey);
                }

                return false;
            }
        } catch (\Throwable $e) {
            Log::warning('Passkey signature verification error: '.$e->getMessage());

            return false;
        }

        return false;
    }

    /**
     * Format EC P-256 (x, y) coordinates into SubjectPublicKeyInfo DER/PEM.
     */
    protected function ecPointsToDer(string $x, string $y): string
    {
        $x = str_pad($x, 32, "\0", STR_PAD_LEFT);
        $y = str_pad($y, 32, "\0", STR_PAD_LEFT);
        $point = "\x04".$x.$y;

        // X.509 SubjectPublicKeyInfo for prime256v1
        $der = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00".$point;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /**
     * Format RSA (n, e) components into SubjectPublicKeyInfo PEM.
     */
    protected function rsaComponentsToDer(string $n, string $e): string
    {
        $modulus = $this->encodeDerInteger($n);
        $exponent = $this->encodeDerInteger($e);
        $rsaSequence = "\x30".$this->encodeDerLength(strlen($modulus.$exponent)).$modulus.$exponent;

        $bitString = "\x03".$this->encodeDerLength(strlen($rsaSequence) + 1)."\x00".$rsaSequence;
        $algorithmIdentifier = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";

        $spki = "\x30".$this->encodeDerLength(strlen($algorithmIdentifier.$bitString)).$algorithmIdentifier.$bitString;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    protected function encodeDerInteger(string $data): string
    {
        $data = ltrim($data, "\x00");
        if (ord($data[0]) & 0x80) {
            $data = "\x00".$data;
        }

        return "\x02".$this->encodeDerLength(strlen($data)).$data;
    }

    protected function encodeDerLength(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }
        $bytes = '';
        while ($len > 0) {
            $bytes = chr($len & 0xFF).$bytes;
            $len >>= 8;
        }

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    /**
     * Convert WebAuthn IEEE P1363 (r || s) or raw signature to ASN.1 DER if required.
     */
    protected function rawSignatureToDer(string $sig): string
    {
        // If already ASN.1 DER (starts with 0x30)
        if (ord($sig[0]) === 0x30) {
            return $sig;
        }

        // IEEE P1363 (64 bytes: 32 bytes r + 32 bytes s)
        if (strlen($sig) === 64) {
            $r = substr($sig, 0, 32);
            $s = substr($sig, 32, 32);

            $r = ltrim($r, "\x00");
            $s = ltrim($s, "\x00");

            if (ord($r[0]) & 0x80) {
                $r = "\x00".$r;
            }
            if (ord($s[0]) & 0x80) {
                $s = "\x00".$s;
            }

            $rDer = "\x02".chr(strlen($r)).$r;
            $sDer = "\x02".chr(strlen($s)).$s;

            return "\x30".chr(strlen($rDer.$sDer)).$rDer.$sDer;
        }

        return $sig;
    }
}
