<?php

namespace App\Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks the unwrapped /api surface as deprecated without breaking older
 * clients. /api/v1 stays the canonical contract.
 */
class LegacyApiDeprecation
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->isLegacy($request)) {
            return $response;
        }

        $response->headers->set('Deprecation', 'true');
        $response->headers->set('Sunset', (string) config(
            'atutu.api.legacy_sunset',
            'Sat, 31 Dec 2027 23:59:59 GMT',
        ));
        $response->headers->set(
            'Link',
            '<'.url('/api/v1').'>; rel="successor-version"',
        );
        $response->headers->set(
            'Warning',
            '299 - "The /api prefix is deprecated; use /api/v1."',
        );

        return $response;
    }

    private function isLegacy(Request $request): bool
    {
        if (! (bool) config('atutu.api.legacy_deprecated', true)) {
            return false;
        }

        return $request->is('api/*')
            && ! $request->is('api/v1', 'api/v1/*');
    }
}
