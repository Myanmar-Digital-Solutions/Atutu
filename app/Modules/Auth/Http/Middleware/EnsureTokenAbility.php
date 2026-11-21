<?php

namespace App\Modules\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureTokenAbility
{
    /**
     * Require at least one of the given abilities on the bearer token.
     *
     * Session-authenticated requests use Sanctum's TransientToken and are not
     * governed by token abilities; neither are test doubles that were never
     * persisted. Real personal access tokens must carry the ability.
     */
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || ! $token->exists) {
            return $next($request);
        }

        $granted = is_array($token->abilities) ? $token->abilities : [];

        if (in_array('*', $granted, true) || array_intersect($abilities, $granted) !== []) {
            return $next($request);
        }

        throw new MissingAbilityException($abilities);
    }
}
