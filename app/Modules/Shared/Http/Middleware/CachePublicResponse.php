<?php

namespace App\Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds conditional-GET support to public catalogue reads. Payload caching
 * stays client-side: the ETag lets PWA and mobile clients revalidate cheaply
 * and receive a bodyless 304 when nothing changed.
 */
class CachePublicResponse
{
    /**
     * Header names the market resolver reads. Kept in one place so a renamed
     * market header still lands in Vary and proxies cannot cross markets.
     *
     * @return list<string>
     */
    private function varyHeaders(): array
    {
        return [
            'Accept-Language',
            (string) config('markets.header_country', 'X-Atutu-Country'),
            (string) config('markets.header_city', 'X-Atutu-City'),
            'Authorization',
        ];
    }

    public function handle(Request $request, Closure $next, ?string $ttl = null): Response
    {
        $response = $next($request);

        if (! $this->isCacheable($request, $response)) {
            return $response;
        }

        $ttl = $ttl !== null && ctype_digit($ttl)
            ? (int) $ttl
            : (int) config('atutu.cache.http_ttl', 300);

        if ($ttl <= 0) {
            return $response;
        }

        $content = (string) $response->getContent();
        $etag = '"'.sha1($content).'"';

        // Public traffic can be cached by proxies; a bearer token may
        // personalise a catalogue response, so those stay browser-private.
        $scope = $request->headers->has('Authorization') ? 'private' : 'public';
        $stale = max($ttl, (int) config('atutu.cache.http_stale_while_revalidate', 600));

        $response->headers->set('ETag', $etag);
        $response->headers->set('Cache-Control', sprintf(
            '%s, max-age=%d, stale-while-revalidate=%d',
            $scope,
            $ttl,
            $stale,
        ));
        $response->headers->set('Vary', $this->varyWith($response));

        if ($this->matchesEtag($request, $etag)) {
            $response->setNotModified();
        }

        return $response;
    }

    private function isCacheable(Request $request, Response $response): bool
    {
        if (! (bool) config('atutu.cache.http_enabled', true)) {
            return false;
        }

        if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return false;
        }

        if ($response->getStatusCode() !== 200 || $response->headers->has('Set-Cookie')) {
            return false;
        }

        $contentType = (string) $response->headers->get('Content-Type', '');

        return $contentType === '' || str_contains($contentType, 'json');
    }

    private function varyWith(Response $response): string
    {
        $vary = array_filter(array_map(
            'trim',
            explode(',', (string) $response->headers->get('Vary', '')),
        ));

        foreach ($this->varyHeaders() as $header) {
            if (! in_array($header, $vary, true)) {
                $vary[] = $header;
            }
        }

        return implode(', ', $vary);
    }

    private function matchesEtag(Request $request, string $etag): bool
    {
        $header = (string) $request->headers->get('If-None-Match', '');

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            if ($candidate === '') {
                continue;
            }

            if ($candidate === '*') {
                return true;
            }

            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }

            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
