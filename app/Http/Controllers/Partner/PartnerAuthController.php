<?php

namespace App\Http\Controllers\Partner;

use App\Modules\Auth\Services\OtpService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\Phone;
use App\Modules\Users\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class PartnerAuthController extends Controller
{
    public function showLogin(Request $request): View|RedirectResponse
    {
        $user = Auth::user();

        if ($user !== null && $user->vendor()->where('vendor_type', 'restaurant')->exists()) {
            return redirect()->route('partner.dashboard');
        }

        return view('partner.login', [
            'phone' => (string) $request->session()->get('partner_phone', ''),
            'codeSent' => $request->session()->has('partner_code_sent'),
        ]);
    }

    public function requestCode(Request $request, OtpService $otp, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
        ]);

        $phone = Phone::normalize($validated['phone']);
        $user = User::query()->byPhone($phone)->first();

        if ($user === null || ! $this->ownerLookup($user)) {
            throw ValidationException::withMessages([
                'phone' => 'No restaurant account uses this phone number.',
            ]);
        }

        try {
            $result = $otp->request($phone);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'phone' => $exception->getMessage() ?: 'Could not send a code right now.',
            ]);
        }

        $audit->log('partner.otp_requested', $user, $user->vendor()->first(), ['phone' => $phone]);

        return redirect()->route('partner.login')
            ->with('partner_phone', $phone)
            ->with('partner_code_sent', true)
            ->with('partner_debug_code', $result['debug_code'] ?? null)
            ->with('status', 'We sent a 6-digit code to your phone.');
    }

    public function login(Request $request, OtpService $otp, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'code' => ['required', 'string', 'max:12'],
        ]);

        $phone = Phone::normalize($validated['phone']);
        $user = User::query()->byPhone($phone)->first();

        if ($user === null || ! $this->ownerLookup($user)) {
            throw ValidationException::withMessages([
                'code' => 'These credentials do not match a restaurant account.',
            ]);
        }

        try {
            [$verified] = $otp->verify($phone, (string) $validated['code']);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'code' => $exception->getMessage() ?: 'That code is not valid anymore.',
            ]);
        }

        if ((int) $verified->id !== (int) $user->id) {
            throw ValidationException::withMessages(['code' => 'That code is not valid anymore.']);
        }

        $vendor = $user->vendor()->first();

        if ($vendor === null || ! $vendor->isRestaurant() || ! $vendor->isActive()) {
            throw ValidationException::withMessages([
                'phone' => 'This restaurant is not active. Contact support.',
            ]);
        }

        Auth::login($user, true);
        $request->session()->regenerate();
        $request->session()->forget(['partner_phone', 'partner_code_sent', 'partner_debug_code']);

        $audit->log('partner.login', $user, $vendor, []);

        return redirect()->intended(route('partner.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('partner.login');
    }

    private function ownerLookup(User $user): bool
    {
        $vendor = $user->vendor()->first();

        return $vendor !== null && $vendor->isRestaurant() && $vendor->isActive();
    }
}
