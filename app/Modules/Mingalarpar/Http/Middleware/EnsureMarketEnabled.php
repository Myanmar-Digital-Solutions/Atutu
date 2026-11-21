<?php

namespace App\Modules\Mingalarpar\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMarketEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('mingalarpar.market.enabled', true), 404, 'The Mingalarpar market is not available.');

        return $next($request);
    }
}
