<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGrabitEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('grabit.enabled', true), 404, 'GrabIT is not available.');

        return $next($request);
    }
}
