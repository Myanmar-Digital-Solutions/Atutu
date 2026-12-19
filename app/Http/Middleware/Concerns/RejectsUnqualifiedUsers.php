<?php

namespace App\Http\Middleware\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The floor every web desk gate shares: a guest is walked to that desk's login
 * page with their intended URL kept, and a signed-in account that must not stay
 * is logged out first — session invalidated, CSRF token regenerated — before it
 * is sent back with the reason. The teardown lives here so no gate can forget it
 * and leave a rejected account's session alive behind the redirect.
 */
trait RejectsUnqualifiedUsers
{
    /**
     * A guest goes to the login page; where they were headed is remembered.
     */
    protected function guestRedirect(string $loginRoute): Response
    {
        return redirect()->guest(route($loginRoute));
    }

    /**
     * A signed-in account is logged out and sent to the login page with the
     * reason filed against the desk's login field.
     */
    protected function rejectToLogin(Request $request, string $loginRoute, string $errorField, string $reason): Response
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route($loginRoute)
            ->withErrors([$errorField => $reason]);
    }
}
