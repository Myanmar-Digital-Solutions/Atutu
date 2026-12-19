<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\RejectsUnqualifiedUsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    use RejectsUnqualifiedUsers;

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user === null) {
            return $this->guestRedirect('admin.login');
        }

        if ($user->isBanned()) {
            return $this->rejectToLogin($request, 'admin.login', 'email', 'This account has been suspended.');
        }

        if (! $user->isAdmin()) {
            abort(403, 'Administrator access required.');
        }

        return $next($request);
    }
}
