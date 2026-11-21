<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserOwnsRestaurant
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user === null) {
            return redirect()->guest(route('partner.login'));
        }

        if ($user->isBanned()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('partner.login')
                ->withErrors(['phone' => 'This account has been suspended.']);
        }

        $vendor = $user->vendor()->first();

        if ($vendor === null || ! $vendor->isRestaurant()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('partner.login')
                ->withErrors(['phone' => 'This account does not manage a restaurant.']);
        }

        if (! $vendor->isActive()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('partner.login')
                ->withErrors(['phone' => 'This restaurant is suspended. Contact support.']);
        }

        $request->attributes->set('restaurant', $vendor);

        return $next($request);
    }
}
