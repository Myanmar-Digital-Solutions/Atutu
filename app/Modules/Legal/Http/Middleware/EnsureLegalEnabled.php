<?php

namespace App\Modules\Legal\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLegalEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.legal.enabled', true), 404, 'Legal practice is disabled.');

        return $next($request);
    }
}
