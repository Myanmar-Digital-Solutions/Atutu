<?php

namespace App\Modules\Meetup\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The kill cord for the whole vertical.
 *
 * A 404 rather than a 403: a member whose operator has not switched Meetup on should not
 * learn that the feature exists somewhere else, and the clients already hide a tile whose
 * endpoints answer nothing.
 */
class EnsureMeetupEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.meetup.enabled', true), 404, 'Meetup is not available.');

        return $next($request);
    }
}
