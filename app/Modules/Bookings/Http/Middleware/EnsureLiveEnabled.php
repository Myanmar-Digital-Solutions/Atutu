<?php

namespace App\Modules\Bookings\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A broadcast costs money the moment it is on air, so an environment that has not
 * wired a stream up must not advertise live screens at all.
 */
class EnsureLiveEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.live.enabled', true), 404, 'Live broadcasts are not available.');

        return $next($request);
    }
}
