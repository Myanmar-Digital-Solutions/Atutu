<?php

namespace App\Modules\Bookings\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTicketsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.tickets.enabled', true), 404, 'Event tickets are not available.');

        return $next($request);
    }
}
