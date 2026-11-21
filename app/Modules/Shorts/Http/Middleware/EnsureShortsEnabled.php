<?php

namespace App\Modules\Shorts\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Publishing video costs storage and moderation attention, so an environment that
 * has not been given the Shorts module must not offer an upload button at all —
 * rather than accept a clip nobody will ever review.
 */
class EnsureShortsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.shorts.enabled', true), 404, 'Shorts are not available.');

        return $next($request);
    }
}
