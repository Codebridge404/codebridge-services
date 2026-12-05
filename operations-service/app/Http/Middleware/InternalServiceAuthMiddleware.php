<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates internal service-to-service HTTP calls using X-Internal-Service-Token.
 */
class InternalServiceAuthMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.auth.internal_token', '');
        $provided = (string) $request->header('X-Internal-Service-Token', '');

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'status' => 'error',
                'code' => 'UNAUTHORIZED_INTERNAL_CALL',
                'message' => 'Valid internal service authentication token is required.',
            ], 401);
        }

        return $next($request);
    }
}
