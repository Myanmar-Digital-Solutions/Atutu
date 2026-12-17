<?php

namespace App\Modules\Security\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(self), geolocation=(self)');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-site');

        if ($request->isSecure()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age=31536000; includeSubDomains; preload',
            );
        }

        if ($request->is('api/*') && ! $this->hasExplicitCachePolicy($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        if (function_exists('header_remove')) {
            @header_remove('X-Powered-By');
        }

        return $response;
    }

    /**
     * Catalogue routes opt into HTTP caching with an explicit max-age. Those
     * responses must keep their policy instead of the API-wide no-store.
     */
    private function hasExplicitCachePolicy(Response $response): bool
    {
        return str_contains(
            strtolower((string) $response->headers->get('Cache-Control', '')),
            'max-age=',
        );
    }
}
