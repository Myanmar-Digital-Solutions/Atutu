<?php

namespace App\Modules\LostFound\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLostFoundEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.lost_found.enabled', true), 404, 'Lost and found is disabled.');

        return $next($request);
    }
}
