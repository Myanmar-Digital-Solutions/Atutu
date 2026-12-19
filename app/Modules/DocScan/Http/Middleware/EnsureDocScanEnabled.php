<?php

namespace App\Modules\DocScan\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The scanner's operator switch, in one place.
 *
 * `atutu.docscan.enabled` false must make the whole vertical absent rather than half-working:
 * a member who can create a document but cannot upload into it has lost work to a settings
 * screen they never opened. So every route in the group — including the anonymous share door —
 * answers the same way before any controller runs.
 */
class EnsureDocScanEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('atutu.docscan.enabled', true)) {
            return response()->json([
                'message' => 'The document scanner is switched off on this server right now.',
            ], 503);
        }

        return $next($request);
    }
}
