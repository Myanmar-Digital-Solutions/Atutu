<?php

namespace App\Modules\Live\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A broadcast deal costs money on the day it airs, so an environment that has not
 * signed one must not advertise a match list at all.
 */
class EnsureLiveHubEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.live_hub.enabled', true), 404, 'The Live hub is not available.');

        return $next($request);
    }
}
