<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user->isBanned()) {
            return response()->json(['message' => 'This account has been suspended.'], 403);
        }

        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Administrator access required.'], 403);
        }

        return $next($request);
    }
}