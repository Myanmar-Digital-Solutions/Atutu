<?php

namespace App\Modules\Tours\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureToursEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.tours.enabled', true), 404, 'Tour bookings are not available.');

        return $next($request);
    }
}
