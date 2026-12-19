<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The kill cord for the whole vertical.
 *
 * A 404 rather than a 403: a member whose operator has not switched VPN on should not learn
 * that the feature exists somewhere else, and the clients already hide a tile whose endpoints
 * answer nothing.
 */
class EnsureVpnEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.vpn.enabled', true), 404, 'VPN is not available.');

        return $next($request);
    }
}
