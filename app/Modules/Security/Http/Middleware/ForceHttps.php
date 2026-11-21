<?php

namespace App\Modules\Security\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ForceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('atutu.security.force_https') || $request->isSecure() || app()->environment('local', 'testing')) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => 'HTTPS is required.'], 403);
        }

        return redirect()->secure($request->getRequestUri());
    }
}
