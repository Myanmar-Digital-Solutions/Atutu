<?php

namespace App\Modules\Cinema\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCinemaEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.cinema.enabled', true), 404, 'Cinema ticketing is not available.');

        return $next($request);
    }
}
