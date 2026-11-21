<?php

namespace App\Modules\Wellness\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureWellnessEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.wellness.enabled', true), 404, 'Wellness appointments are not available.');

        return $next($request);
    }
}
