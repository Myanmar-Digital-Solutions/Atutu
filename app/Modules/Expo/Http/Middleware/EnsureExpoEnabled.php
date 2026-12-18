<?php

namespace App\Modules\Expo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureExpoEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.expo.enabled', true), 404, 'Trade expo pages are not available.');

        return $next($request);
    }
}
