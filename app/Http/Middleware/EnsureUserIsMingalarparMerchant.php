<?php

namespace App\Http\Middleware;

use App\Modules\Mingalarpar\Services\MarketMerchantService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsMingalarparMerchant
{
    public function __construct(private readonly MarketMerchantService $merchants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user === null) {
            return redirect()->guest(route('merchant.login'));
        }

        if ($user->isBanned()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('merchant.login')
                ->withErrors(['email' => 'This account has been suspended.']);
        }

        try {
            $request->attributes->set('merchant', $this->merchants->merchantFor($user));
        } catch (AuthorizationException) {
            abort(403, 'You do not manage a Mingalarpar merchant account.');
        }

        return $next($request);
    }
}
