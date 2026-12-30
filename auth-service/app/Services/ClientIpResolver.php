<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Resolves the verified client IP address (IPv4 or IPv6) safely through
 * configured trusted proxies and Cloudflare without trusting arbitrary
 * client-supplied forwarded headers.
 */
class ClientIpResolver
{
    public static function resolve(Request $request): string
    {
        // Only inspect CF-Connecting-IP when the immediate peer is a configured trusted proxy.
        if ($request->isFromTrustedProxy()) {
            $cfIp = trim((string) $request->header('CF-Connecting-IP', ''));
            if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
                return $cfIp;
            }
        }

        $ip = $request->ip();
        if (is_string($ip) && $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }

        $remoteAddr = (string) $request->server('REMOTE_ADDR', '127.0.0.1');

        return filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '127.0.0.1';
    }
}
