<?php

namespace App\Modules\Games\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A games shelf promises ATT for a score, and every payout has to be signed off by
 * somebody who is being paid to look. An environment that has not staffed the review
 * queue must not invite claims it will leave unread.
 */
class EnsureGamesEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.games.enabled', true), 404, 'The Games hub is not available.');

        return $next($request);
    }
}
