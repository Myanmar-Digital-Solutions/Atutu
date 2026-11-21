<?php

namespace App\Modules\Bookings\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBookingsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.bookings.enabled', true), 404, 'Stays are not available.');

        return $next($request);
    }
}
