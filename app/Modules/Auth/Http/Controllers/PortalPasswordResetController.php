<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Services\PortalPasswordResetService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PortalPasswordResetController extends Controller
{
    public function __construct(
        private readonly PortalPasswordResetService $passwords,
    ) {}

    public function showRequest(Request $request): View
    {
        $portal = (string) $request->route('portal');
        $meta = $this->passwords->portal($portal);

        return view('portal.password.forgot', [
            'portal' => $portal,
            'portalName' => $meta['label'],
            'formAction' => $request->url(),
            'loginUrl' => route($meta['login_route']),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function sendLink(Request $request): RedirectResponse
    {
        $portal = (string) $request->route('portal');
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $this->passwords->request($portal, $validated['email']);

        return back()->with(
            'status',
            'If that email belongs to an account, we sent a password reset link. Check your inbox and spam folder.',
        );
    }

    public function showReset(Request $request, int $user, string $token): View
    {
        $portal = (string) $request->route('portal');
        $meta = $this->passwords->portal($portal);

        return view('portal.password.reset', [
            'portal' => $portal,
            'portalName' => $meta['label'],
            'formAction' => $request->url(),
            'loginUrl' => route($meta['login_route']),
            'userId' => $user,
            'token' => $token,
            'status' => $request->session()->get('status'),
        ]);
    }

    public function updatePassword(Request $request, int $user, string $token): RedirectResponse
    {
        $portal = (string) $request->route('portal');
        $meta = $this->passwords->portal($portal);

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        try {
            $this->passwords->reset($portal, $user, $token, $validated['password']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route($meta['login_route'])
            ->with('status', 'Your password has been reset. Sign in with your new password.');
    }
}
