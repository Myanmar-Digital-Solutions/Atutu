<?php

namespace App\Modules\Shared\Http\Middleware;

use App\Modules\Users\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Identify a bearer token on a route that also serves guests.
 *
 * A public catalogue and a gated stream answer the same URL differently, and the
 * `auth:sanctum` group cannot host either: switching token off must not turn a
 * free-to-air match page into a 401. So the token is read if it is valid and simply
 * ignored if it is not — the route stays public, the answer stays per-viewer.
 */
class ResolveOptionalViewer
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() !== null && $request->user() === null) {
            try {
                $user = Auth::guard('sanctum')->user();
            } catch (Throwable) {
                $user = null;
            }

            if ($user !== null) {
                $request->setUserResolver(fn (): User => $user);
            }
        }

        return $next($request);
    }
}
