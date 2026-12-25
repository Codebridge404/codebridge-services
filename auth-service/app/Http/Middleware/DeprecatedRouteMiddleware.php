<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks legacy alias API routes with RFC 9745 / RFC 8594 / RFC 8288 deprecation
 * headers while preserving backward compatibility until the scheduled sunset date.
 */
class DeprecatedRouteMiddleware
{
    /**
     * RFC 9745 structured date (@<unix-timestamp>) for 2026-12-25T00:00:00Z.
     */
    public const DEFAULT_DEPRECATION = '@1798156800';

    /**
     * RFC 8594 HTTP-date for scheduled removal.
     */
    public const DEFAULT_SUNSET = 'Thu, 01 Apr 2027 00:00:00 GMT';

    public function handle(
        Request $request,
        Closure $next,
        string $replacement = '',
        string $sunset = self::DEFAULT_SUNSET,
        string $deprecation = self::DEFAULT_DEPRECATION
    ): Response {
        $response = $next($request);

        $response->headers->set('Deprecation', $deprecation);
        $response->headers->set('Sunset', $sunset);

        if ($replacement !== '') {
            $resolvedReplacement = $this->resolveReplacementPath($request, $replacement);
            $response->headers->set('Link', sprintf('<%s>; rel="successor-version"', $resolvedReplacement), false);
            $response->headers->set('X-Deprecated-Replacement', $resolvedReplacement);
        }

        return $response;
    }

    private function resolveReplacementPath(Request $request, string $template): string
    {
        $parameters = $request->route()?->parameters() ?? [];

        foreach ($parameters as $name => $value) {
            if ($value instanceof Model) {
                $stringValue = (string) $value->getRouteKey();
            } elseif (is_scalar($value) || $value instanceof \Stringable) {
                $stringValue = (string) $value;
            } else {
                continue;
            }

            $encoded = rawurlencode($stringValue);
            $template = str_replace(
                ['{'.$name.'}', '{'.$name.'?}'],
                $encoded,
                $template
            );
        }

        return $template;
    }
}
