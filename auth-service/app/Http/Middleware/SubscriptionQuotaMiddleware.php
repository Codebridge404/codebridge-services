<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 3 - Freemium Quota Middleware
 */

namespace App\Http\Middleware;

use App\Models\Organization\Tenant;
use App\Models\Subscription\SaasSubscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SubscriptionQuotaMiddleware
{
    public const FREE_FOREVER_LIMIT = 5;

    /**
     * Enforce graceful freemium quota (5 active subscriptions on free_personal) without locking existing records.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenantId = $request->header('X-Tenant-Id') ?? $user?->tenant_id;

        if (! $tenantId) {
            return $next($request);
        }

        $tenant = Tenant::find((int) $tenantId);
        if ($tenant && $tenant->client_tier === 'free_personal') {
            $count = SaasSubscription::query()
                ->forTenant((int) $tenantId)
                ->whereIn('status', ['active', 'trial'])
                ->count();

            if ($count >= self::FREE_FOREVER_LIMIT) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUBSCRIPTION_QUOTA_REACHED',
                    'message' => 'Free Forever plan allows up to 5 active tracked subscriptions. Upgrade to Pro or Enterprise for unlimited tracking.',
                    'limit' => self::FREE_FOREVER_LIMIT,
                    'current_count' => $count,
                ], 402);
            }
        }

        return $next($request);
    }
}
