<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Http\Requests\RequestEmailOtpRequest;
use App\Modules\Auth\Http\Requests\RequestOtpRequest;
use App\Modules\Auth\Http\Requests\VerifyEmailOtpRequest;
use App\Modules\Auth\Http\Requests\VerifyOtpRequest;
use App\Modules\Auth\Services\MobileTokenService;
use App\Modules\Auth\Services\OtpService;
use App\Modules\Devices\Services\DeviceTracker;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\Phone;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function requestOtp(
        RequestOtpRequest $request,
        OtpService $otp,
        AuditLogger $audit,
    ): JsonResponse {
        $phone = Phone::normalize($request->string('phone')->toString());

        if (! config('atutu.security.registration_enabled', true)
            && ! User::withTrashed()->byPhone($phone)->exists()) {
            return response()->json(['message' => 'New registrations are currently closed.'], 403);
        }

        $result = $otp->request($phone);

        $audit->log('otp.requested', null, null, ['phone' => $phone]);

        return response()->json($result);
    }

    public function verifyOtp(
        VerifyOtpRequest $request,
        OtpService $otp,
        AuditLogger $audit,
        DeviceTracker $devices,
        MobileTokenService $tokens,
    ): JsonResponse {
        $phone = Phone::normalize($request->string('phone')->toString());

        [$user, $created] = $otp->verify(
            $phone,
            $request->string('code')->toString(),
            $request->input('account_type'),
        );

        return $this->issueSession($request, $user, $created, $audit, $devices, $tokens);
    }

    public function requestEmailOtp(
        RequestEmailOtpRequest $request,
        OtpService $otp,
        AuditLogger $audit,
    ): JsonResponse {
        $email = strtolower(trim($request->string('email')->toString()));
        $isNewAddress = ! User::withTrashed()->byEmail($email)->exists();

        $result = $otp->requestEmail(
            $request->string('email')->toString(),
            $request->filled('name') ? $request->string('name')->trim()->toString() : null,
        );

        $audit->log('otp.email_requested', null, null, [
            'email' => $email,
            'registration' => $isNewAddress,
        ]);

        return response()->json($result);
    }

    public function verifyEmailOtp(
        VerifyEmailOtpRequest $request,
        OtpService $otp,
        AuditLogger $audit,
        DeviceTracker $devices,
        MobileTokenService $tokens,
    ): JsonResponse {
        [$user, $created] = $otp->verifyEmail(
            $request->string('email')->toString(),
            $request->string('code')->toString(),
            $request->input('account_type'),
        );

        return $this->issueSession($request, $user, $created, $audit, $devices, $tokens);
    }

    public function verifyFirebase(
        Request $request,
        OtpService $otp,
        AuditLogger $audit,
        DeviceTracker $devices,
        MobileTokenService $tokens,
    ): JsonResponse {
        if (is_string($request->input('account_type'))) {
            $request->merge([
                'account_type' => strtolower(trim($request->input('account_type'))) ?: null,
            ]);
        }

        $validated = $request->validate([
            'id_token' => ['required', 'string', 'max:8000'],
            'account_type' => ['nullable', Rule::in(User::ACCOUNT_TYPES)],
        ]);

        [$user, $created] = $otp->verifyFirebase($validated['id_token'], $validated['account_type'] ?? null);

        return $this->issueSession($request, $user, $created, $audit, $devices, $tokens);
    }

    /**
     * Offline sign-in for pre-provisioned accounts: the member already has a
     * PIN set (while online or by their admin), so no SMS is needed.
     */
    public function loginWithPin(
        Request $request,
        AuditLogger $audit,
        DeviceTracker $devices,
        MobileTokenService $tokens,
    ): JsonResponse {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'pin' => ['required', 'string', 'regex:/^\d{4,8}$/'],
        ]);

        $phone = Phone::normalize($validated['phone']);
        $user = User::query()->byPhone($phone)->first();

        if ($user === null || $user->pin_hash === null) {
            $audit->log('auth.pin_failed', null, null, ['phone' => $phone]);

            return response()->json(['message' => 'Invalid phone or PIN.'], 401);
        }

        if ($user->pin_locked_until !== null && $user->pin_locked_until->isFuture()) {
            return response()->json(['message' => 'Too many failed attempts. Try again later.'], 429);
        }

        if ($user->isBanned() || $user->isDeactivated()) {
            return response()->json(['message' => 'This account is not available.'], 403);
        }

        if (! Hash::check($validated['pin'], $user->pin_hash)) {
            $attempts = (int) $user->pin_failed_attempts + 1;
            // The same knobs that meter the limiter own the lockout, otherwise an
            // operator who raises the attempt limit still gets a 5-try freeze.
            $lockAfter = max(1, (int) config('atutu.limits.pin_login', 5));
            $lockMinutes = max(1, (int) config('atutu.limits.pin_login_window', 15));

            $user->forceFill([
                'pin_failed_attempts' => $attempts,
                'pin_locked_until' => $attempts >= $lockAfter ? now()->addMinutes($lockMinutes) : null,
            ])->save();

            $audit->log('auth.pin_failed', $user, $user, ['phone' => $phone]);

            return response()->json(['message' => 'Invalid phone or PIN.'], 401);
        }

        $user->forceFill([
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();

        return $this->issueSession($request, $user, false, $audit, $devices, $tokens);
    }

    public function setPin(Request $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{4,8}$/'],
        ]);

        $user = $request->user();

        $user->forceFill([
            'pin_hash' => Hash::make($validated['pin']),
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();

        $audit->log('auth.pin_set', $user, $user);

        return response()->json(['ok' => true]);
    }

    public function removePin(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();

        $user->forceFill([
            'pin_hash' => null,
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();

        $audit->log('auth.pin_removed', $user, $user);

        return response()->json(['ok' => true]);
    }

    private function issueSession(
        Request $request,
        User $user,
        bool $created,
        AuditLogger $audit,
        DeviceTracker $devices,
        MobileTokenService $tokens,
    ): JsonResponse {
        $deviceName = $request->string('device_name')->trim()->toString()
            ?: $request->string('device_id')->trim()->toString()
            ?: 'mobile';

        $issued = $tokens->issue($user, $request, $deviceName);

        $this->registerPushToken($request, $user->id);
        $this->attachInstall($request, $user, $devices);

        $audit->log($created ? 'account.registered' : 'auth.login', $user, $user, [
            'phone' => $user->phone,
            'device' => $deviceName,
            'platform' => $request->input('platform'),
        ]);

        return response()->json($issued + [
            'user' => (new UserResource($user->refresh()))->asSelf(),
            'is_new' => $created,
        ]);
    }

    public function refresh(
        Request $request,
        MobileTokenService $tokens,
        AuditLogger $audit,
    ): JsonResponse {
        $current = $request->user()->currentAccessToken();

        abort_unless($current instanceof PersonalAccessToken, 401, 'A refresh token is required.');

        $issued = $tokens->rotate($current, $request);
        $user = $request->user();

        $audit->log('auth.refreshed', $user, $user, [
            'device' => $current->name,
        ]);

        return response()->json($issued + [
            'user' => (new UserResource($user->refresh()))->asSelf(),
            'is_new' => false,
        ]);
    }

    public function logout(
        Request $request,
        MobileTokenService $tokens,
        AuditLogger $audit,
    ): JsonResponse {
        $user = $request->user();
        $current = $user->currentAccessToken();

        if ($current instanceof PersonalAccessToken) {
            $tokens->revokeSession($current);
        }

        $audit->log('auth.logout', $user, $user);

        return response()->json(['ok' => true]);
    }

    private function registerPushToken(Request $request, int $userId): void
    {
        $pushToken = $request->string('push_token')->trim()->toString();

        if ($pushToken === '') {
            return;
        }

        // Never let a signed-in user claim a push token already registered to
        // another account; only unowned tokens or the user's own may be bound.
        $existing = DeviceToken::query()->where('token', $pushToken)->first();

        if ($existing !== null && $existing->user_id !== $userId) {
            return;
        }

        DeviceToken::query()->updateOrCreate(
            ['token' => $pushToken],
            [
                'user_id' => $userId,
                'platform' => $request->input('platform', 'android'),
                'device_name' => $request->input('device_name'),
                'last_used_at' => now(),
            ],
        );
    }

    private function attachInstall(Request $request, User $user, DeviceTracker $devices): void
    {
        $installId = $request->string('install_id')->trim()->toString();

        if ($installId === '') {
            return;
        }

        try {
            $devices->claimForLogin($user, $installId, [
                'platform' => $request->input('platform', 'android'),
                'device_name' => $request->input('device_name'),
                'app_version' => $request->input('app_version'),
                'os_version' => $request->input('os_version'),
                'push_token' => $request->input('push_token'),
            ], $request);
        } catch (\Throwable $exception) {
            Log::warning('Attaching install to account failed.', [
                'install_id' => $installId,
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
