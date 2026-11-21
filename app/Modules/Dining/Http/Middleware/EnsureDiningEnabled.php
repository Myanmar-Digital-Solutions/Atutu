<?php

namespace App\Modules\Dining\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDiningEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.dining.enabled', true), 404, 'Dining reservations are not available.');

        return $next($request);
    }
}
