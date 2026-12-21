<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class PosPinLockout
{
    public function handle(Request $request, Closure $next)
    {
        $key = 'pos-pin-failures:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['status' => 'error', 'message' => 'Too many failed PIN attempts.'], 429)
                ->header('Retry-After', RateLimiter::availableIn($key));
        }

        $response = $next($request);
        if ($response->getStatusCode() === 403) {
            RateLimiter::hit($key, 900);
        }

        return $response;
    }
}
