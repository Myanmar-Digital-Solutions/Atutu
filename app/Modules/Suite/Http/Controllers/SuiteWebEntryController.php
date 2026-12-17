<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Http\Middleware\EnsureSuiteWebWorkspace;
use App\Modules\Suite\Support\SuiteWebEntry;
use App\Modules\Users\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The receiving end of the hand-off from a token-holding desk. This is the only
 * place the ticket is spent, because the API group never starts a session.
 *
 * Nothing the ticket carries is trusted twice: the account is looked up again,
 * re-checked against a suspension, and the workspace named on it is only a
 * preference — the gate still decides whether this seat may open it.
 */
class SuiteWebEntryController extends Controller
{
    public function __construct(private readonly SuiteWebEntry $entries) {}

    public function show(Request $request, string $ticket): RedirectResponse
    {
        $seat = $this->entries->consume($ticket);

        $user = $seat === null ? null : User::query()->find($seat['user_id']);

        if ($user === null || $user->isBanned()) {
            // Spent, forged or stale. The seller door is the honest answer, and
            // no message would reach a tab that has already moved on.
            return redirect()->route('merchant.login');
        }

        // Named rather than Auth::login(): this request is reached from a desk
        // that authenticated by bearer token, and a long-lived process would
        // still have that token guard as the default one here.
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        if ($seat['workspace_id'] !== null) {
            session()->put(EnsureSuiteWebWorkspace::SESSION_KEY, (int) $seat['workspace_id']);
        }

        return redirect()->route('suite.home');
    }
}
