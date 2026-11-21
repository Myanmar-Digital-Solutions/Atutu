<?php

namespace App\Modules\MarketPrices\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMarketPricesEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('market_prices.enabled', true), 404, 'Market prices are disabled.');

        return $next($request);
    }
}
