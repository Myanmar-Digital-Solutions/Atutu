<?php

namespace App\Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LogApiRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = hrtime(true);

        $response = $next($request);

        if (! $request->is('api/*')) {
            return $response;
        }

        $durationMs = (hrtime(true) - $start) / 1_000_000;

        $context = [
            'method' => $request->getMethod(),
            'path' => $request->path(),
            'status' => $response->getStatusCode(),
            'duration_ms' => round($durationMs, 1),
            'user_id' => $request->user()?->id,
            'ip' => $request->ip(),
        ];

        $slowThreshold = (int) config('atutu.observability.slow_request_ms', 1000);

        if ($response->getStatusCode() >= 500 || $durationMs >= $slowThreshold) {
            Log::warning('API request completed slowly or with a server error.', $context);
        } else {
            Log::debug('API request completed.', $context);
        }

        return $response;
    }
}
