<?php

namespace App\Modules\Mate\Http\Middleware;

use App\Modules\Mate\Support\MateAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One door for every Mate endpoint.
 *
 * The check asks two questions rather than one: whether this deploy switched the vertical on, and
 * whether the launcher tile is still active. A member who turns Mate off in the admin panel should
 * find the API answering 404 as well, otherwise the tile disappears while the screens behind it
 * keep working — and the only way to reach them is a bookmark.
 */
class EnsureMateEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app(MateAccess::class)->available(), 404, 'Mate is not available on this install.');

        return $next($request);
    }
}
