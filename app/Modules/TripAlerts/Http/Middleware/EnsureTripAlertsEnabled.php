<?php

namespace App\Modules\TripAlerts\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTripAlertsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.trip_alerts.enabled', true), 404, 'Arrival alerts are not available.');

        return $next($request);
    }
}
