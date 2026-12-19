<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\RejectsUnqualifiedUsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserOwnsRestaurant
{
    use RejectsUnqualifiedUsers;

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user === null) {
            return $this->guestRedirect('partner.login');
        }

        if ($user->isBanned()) {
            return $this->rejectToLogin($request, 'partner.login', 'phone', 'This account has been suspended.');
        }

        $vendor = $user->vendor()->first();

        if ($vendor === null || ! $vendor->isRestaurant()) {
            return $this->rejectToLogin($request, 'partner.login', 'phone', 'This account does not manage a restaurant.');
        }

        if (! $vendor->isActive()) {
            return $this->rejectToLogin($request, 'partner.login', 'phone', 'This restaurant is suspended. Contact support.');
        }

        $request->attributes->set('restaurant', $vendor);

        return $next($request);
    }
}
