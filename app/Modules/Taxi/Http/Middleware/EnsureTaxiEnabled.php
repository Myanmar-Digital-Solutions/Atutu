<?php

namespace App\Modules\Taxi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTaxiEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.taxi.enabled', true), 404, 'Taxi is not available.');

        return $next($request);
    }
}
