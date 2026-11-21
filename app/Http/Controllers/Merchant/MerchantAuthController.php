<?php

namespace App\Http\Controllers\Merchant;

use App\Modules\Mingalarpar\Services\MarketMerchantService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MerchantAuthController extends Controller
{
    public function showLoginForm(MarketMerchantService $merchants): View|RedirectResponse
    {
        $user = Auth::user();

        if ($user !== null && ! $user->isBanned() && $this->managesMerchant($merchants, $user)) {
            return redirect()->route('merchant.dashboard');
        }

        return view('merchant.login');
    }

    public function login(Request $request, MarketMerchantService $merchants): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->byEmail($credentials['email'])->first();

        if (
            $user === null
            || $user->isBanned()
            || $user->password === null
            || ! Hash::check($credentials['password'], $user->password)
            || ! $this->managesMerchant($merchants, $user)
        ) {
            throw ValidationException::withMessages([
                'email' => 'These credentials do not match a Mingalarpar merchant account.',
            ]);
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->intended(route('merchant.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('merchant.login');
    }

    private function managesMerchant(MarketMerchantService $merchants, User $user): bool
    {
        try {
            $merchants->merchantFor($user);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }
}
