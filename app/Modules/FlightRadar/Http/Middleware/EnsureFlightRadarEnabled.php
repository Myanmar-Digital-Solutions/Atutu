<?php

namespace App\Modules\FlightRadar\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFlightRadarEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('flight_radar.enabled', true), 404, 'Flight radar is disabled.');

        return $next($request);
    }
}
