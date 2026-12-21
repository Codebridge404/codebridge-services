<?php

namespace App\Http\Middleware;

use App\Services\PasskeyService;
use App\Services\UserAuthorizationService;
use Closure;
use Illuminate\Http\Request;

final class RequirePlatformAdmin
{
    public function handle(Request $request, Closure $next, ?string $mode = null)
    {
        $actor = $request->user();
        abort_unless(UserAuthorizationService::hasPlatformSuperAdminRole($actor), 403);

        if ($mode === 'reauth') {
            $service = app(PasskeyService::class);
            $grant = $request->header('X-Grant-Token') ?? $request->header('X-Reauth-Token') ?? $request->input('grant_token');
            if (! is_string($grant) || ! $service->consumeReauthGrantToken($actor, $service->resolveSessionId($request, $actor), $grant, 'platform_admin')) {
                return response()->json(['success' => false, 'code' => 'REAUTHENTICATION_REQUIRED',
                    'message' => 'Reauthenticate for this platform action.'], 403);
            }
        }

        return $next($request);
    }
}
