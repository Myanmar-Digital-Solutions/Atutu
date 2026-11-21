<?php

namespace App\Modules\Awards\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Voting takes money and prints a winner, so an environment that has not been given
 * an awards season must not show a ballot at all rather than reject it on submit.
 */
class EnsureAwardsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.awards.enabled', true), 404, 'Award voting is not available.');

        return $next($request);
    }
}
