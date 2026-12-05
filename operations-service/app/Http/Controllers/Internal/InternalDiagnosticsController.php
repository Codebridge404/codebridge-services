<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Support\SchemaGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Internal health & 24-hour module request metrics endpoint for auth-service diagnostics aggregation.
 * Never exposes request bodies, tokens, or personal data.
 */
class InternalDiagnosticsController extends Controller
{
    public function metrics(Request $request): JsonResponse
    {
        $checkedAt = now()->toIso8601String();
        $dbHealthy = false;
        $cacheHealthy = false;

        try {
            DB::select('SELECT 1');
            $dbHealthy = true;
        } catch (\Throwable) {
        }

        try {
            $probeKey = 'diag_probe:' . uniqid('', true);
            Cache::put($probeKey, '1', 5);
            $cacheHealthy = Cache::get($probeKey) === '1';
        } catch (\Throwable) {
        }

        $serviceStatus = $dbHealthy && $cacheHealthy
            ? 'healthy'
            : ($dbHealthy ? 'degraded' : 'unhealthy');

        $windowEnd = now();
        $windowStart = $windowEnd->copy()->subHours(24);

        $rawPrefixes = (string) $request->query('prefixes', '');
        $prefixes = array_values(array_filter(array_map('trim', explode(',', $rawPrefixes))));

        if (! SchemaGuard::hasTable('api_request_logs')) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'service' => [
                        'name' => 'operations-service',
                        'status' => $serviceStatus,
                        'checked_at' => $checkedAt,
                    ],
                    'requests_24h' => [
                        'total' => 0,
                        'server_errors' => 0,
                        'status' => 'unavailable',
                        'window_start' => $windowStart->toIso8601String(),
                        'window_end' => $windowEnd->toIso8601String(),
                        'source' => 'operations-service.api_request_logs',
                    ],
                ],
            ]);
        }

        $query = DB::table('api_request_logs')
            ->where('created_at', '>=', $windowStart)
            ->where('created_at', '<=', $windowEnd);

        if ($prefixes !== []) {
            $query->where(function ($q) use ($prefixes) {
                foreach ($prefixes as $prefix) {
                    $normalized = ltrim($prefix, '/');
                    $escaped = SchemaGuard::escapeLike($normalized);
                    $q->orWhere('path', 'like', $escaped . '%')
                        ->orWhere('path', 'like', '/' . $escaped . '%');
                }
            });
        }

        $row = $query->selectRaw(
            'COUNT(*) as total_count, SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) as server_error_count'
        )->first();

        return response()->json([
            'status' => 'success',
            'data' => [
                'service' => [
                    'name' => 'operations-service',
                    'status' => $serviceStatus,
                    'checked_at' => $checkedAt,
                ],
                'requests_24h' => [
                    'total' => (int) ($row->total_count ?? 0),
                    'server_errors' => (int) ($row->server_error_count ?? 0),
                    'status' => 'complete',
                    'window_start' => $windowStart->toIso8601String(),
                    'window_end' => $windowEnd->toIso8601String(),
                    'source' => 'operations-service.api_request_logs',
                ],
            ],
        ]);
    }
}
