<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Collapses accidental double submits (double click, retry after a slow
 * response) into a single side effect for admin write endpoints.
 */
class PreventDuplicateSubmission
{
    private const WINDOW_SECONDS = 10;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $key = $this->fingerprint($request);

        if (! Cache::add($key, true, self::WINDOW_SECONDS)) {
            return back()->with('status', 'That request was already processed.');
        }

        try {
            $response = $next($request);
        } catch (\Throwable $exception) {
            // Let the admin correct validation errors and resubmit.
            Cache::forget($key);

            throw $exception;
        }

        if ($response->getStatusCode() >= 400) {
            Cache::forget($key);
        }

        return $response;
    }

    private function fingerprint(Request $request): string
    {
        $payload = array_filter(
            $request->except(['_token', '_method']),
            fn ($value): bool => ! $value instanceof UploadedFile,
        );

        return 'admin-submit:'
            .($request->user()?->id ?? $request->ip())
            .':'.sha1($request->method().'|'.$request->path().'|'.serialize($payload));
    }
}
