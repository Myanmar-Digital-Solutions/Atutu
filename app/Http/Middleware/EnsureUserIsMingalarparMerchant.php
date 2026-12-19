<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\RejectsUnqualifiedUsers;
use App\Modules\Mingalarpar\Services\MarketMerchantService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsMingalarparMerchant
{
    use RejectsUnqualifiedUsers;

    public function __construct(private readonly MarketMerchantService $merchants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user === null) {
            return $this->guestRedirect('merchant.login');
        }

        if ($user->isBanned()) {
            return $this->rejectToLogin($request, 'merchant.login', 'email', 'This account has been suspended.');
        }

        try {
            $request->attributes->set('merchant', $this->merchants->merchantFor($user));
        } catch (AuthorizationException) {
            abort(403, 'You do not manage a Mingalarpar merchant account.');
        }

        return $next($request);
    }
}
