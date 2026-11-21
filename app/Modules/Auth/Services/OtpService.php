<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Mail\OtpMail;
use App\Modules\Auth\Models\PhoneOtp;
use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Integrations\Sms\Drivers\LogSmsSender;
use App\Modules\Integrations\Sms\SmsManager;
use App\Modules\Shared\Support\Phone;
use App\Modules\Users\Events\UserRegistered;
use App\Modules\Users\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class OtpService
{
    public function __construct(
        private readonly SmsSender $sms,
        private readonly FirebaseIdTokenVerifier $firebase,
    ) {}

    /**
     * @return array{expires_in: int, debug_code?: string}
     */
    public function request(string $phone): array
    {
        if (config('services.sms.driver') === 'firebase') {
            throw ValidationException::withMessages([
                'phone' => ['Firebase phone authentication is enabled. Send the code with the Firebase client SDK and call /auth/firebase/verify.'],
            ]);
        }

        $ttl = $this->ttl();
        $cooldown = $this->resendCooldown();

        $recent = PhoneOtp::query()
            ->where('phone', $phone)
            ->where('created_at', '>', now()->subSeconds($cooldown))
            ->exists();

        if ($recent) {
            throw new TooManyRequestsHttpException(
                $cooldown,
                'Please wait a moment before requesting another code.',
            );
        }

        PhoneOtp::query()
            ->where('phone', $phone)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $fixedCode = $this->fixedCode();
        $code = $fixedCode
            ?? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        PhoneOtp::create([
            'phone' => $phone,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addSeconds($ttl),
        ]);

        // The fixed code is known to the app, so there is nothing to deliver.
        if ($fixedCode === null) {
            try {
                $this->sms->send(
                    $phone,
                    $this->message($code, $ttl),
                );
            } finally {
                // A failed SMS must not stop the email copy from going out.
                $this->sendEmailCopy($phone, $code, $ttl);
            }
        }

        $result = ['expires_in' => $ttl];

        $usesLogDriver = $this->sms instanceof LogSmsSender
            || ($this->sms instanceof SmsManager && $this->sms->driverName() === 'log');

        if (app()->environment('local') && $usesLogDriver) {
            $result['debug_code'] = $code;
        }

        return $result;
    }

    /**
     * @return array{0: User, 1: bool} The user and whether the account was just created.
     */
    public function verify(string $phone, string $code, ?string $accountType = null): array
    {
        [$user, $created] = $this->fixedCodeMatches($code) || $this->fallbackCodeMatches($code)
            ? DB::transaction(function () use ($phone, $accountType) {
                PhoneOtp::query()
                    ->where('phone', $phone)
                    ->whereNull('consumed_at')
                    ->update(['consumed_at' => now()]);

                return $this->resolveUser($phone, $accountType);
            })
            : $this->verifyStoredCode(
                'phone',
                $phone,
                $code,
                fn (PhoneOtp $pending) => $this->resolveUser($phone, $accountType),
            );

        return $this->completeVerification($user, $created);
    }

    /**
     * @return array{expires_in: int, debug_code?: string}
     */
    public function requestEmail(string $email, ?string $name = null): array
    {
        $email = strtolower(trim($email));
        $name = $name === null ? null : trim($name);

        if (! config('atutu.otp.email_login', true)) {
            throw new HttpException(403, 'Email login is not enabled.');
        }

        $user = User::withTrashed()->byEmail($email)->first();

        if ($user === null) {
            if ($name === null || mb_strlen($name) < 2) {
                throw ValidationException::withMessages([
                    'email' => ['No account is registered with this email address.'],
                ]);
            }

            if (! config('atutu.security.registration_enabled', true)) {
                throw new HttpException(403, 'New registrations are currently closed.');
            }
        }

        $ttl = $this->ttl();
        $cooldown = $this->resendCooldown();

        $recent = PhoneOtp::query()
            ->where('email', $email)
            ->where('created_at', '>', now()->subSeconds($cooldown))
            ->exists();

        if ($recent) {
            throw new TooManyRequestsHttpException(
                $cooldown,
                'Please wait a moment before requesting another code.',
            );
        }

        PhoneOtp::query()
            ->where('email', $email)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $fixedCode = $this->fixedCode();
        $code = $fixedCode
            ?? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        PhoneOtp::create([
            'email' => $email,
            'name' => $user === null ? $name : null,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addSeconds($ttl),
        ]);

        $delivered = false;

        if ($fixedCode === null) {
            try {
                Mail::to($email)->send(new OtpMail($code, max(1, (int) ceil($ttl / 60))));
                $delivered = true;
            } catch (\Throwable $exception) {
                // A broken mail transport must not fail the OTP request itself.
                Log::warning('OTP email delivery failed.', [
                    'email' => $email,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $result = ['expires_in' => $ttl];

        // Keep local sign-in usable while SMTP is misconfigured or missing a
        // password: if the code was never delivered, return it for the client.
        if (app()->environment('local') && (config('mail.default') === 'log' || ! $delivered)) {
            $result['debug_code'] = $code;
        }

        return $result;
    }

    /**
     * Email login is for existing accounts only; it never creates one.
     *
     * @return array{0: User, 1: bool}
     */
    public function verifyEmail(string $email, string $code, ?string $accountType = null): array
    {
        $email = strtolower(trim($email));

        [$user, $created] = $this->fixedCodeMatches($code) || $this->fallbackCodeMatches($code)
            ? DB::transaction(function () use ($email, $accountType) {
                $pending = PhoneOtp::query()
                    ->where('email', $email)
                    ->whereNull('consumed_at')
                    ->latest('id')
                    ->first();

                PhoneOtp::query()
                    ->where('email', $email)
                    ->whereNull('consumed_at')
                    ->update(['consumed_at' => now()]);

                return $this->resolveUserByEmail($email, $pending?->name, $accountType);
            })
            : $this->verifyStoredCode(
                'email',
                $email,
                $code,
                fn (PhoneOtp $pending) => $this->resolveUserByEmail($email, $pending->name, $accountType),
            );

        return $this->completeVerification($user, $created);
    }

    /**
     * Verify a Firebase Phone Auth ID token and sign the phone's owner in.
     *
     * @return array{0: User, 1: bool}
     */
    public function verifyFirebase(string $idToken, ?string $accountType = null): array
    {
        if (config('services.sms.driver') !== 'firebase') {
            throw ValidationException::withMessages([
                'id_token' => ['Firebase phone authentication is not enabled.'],
            ]);
        }

        $claims = $this->firebase->verify($idToken);
        $phone = Phone::normalize((string) $claims['phone_number']);

        if (! Phone::isValid($phone)) {
            throw ValidationException::withMessages([
                'id_token' => ['Firebase token is missing a verified phone number.'],
            ]);
        }

        if (! config('atutu.security.registration_enabled', true)
            && ! User::withTrashed()->byPhone($phone)->exists()) {
            throw new HttpException(403, 'New registrations are currently closed.');
        }

        [$user, $created] = DB::transaction(fn () => $this->resolveUser($phone, $accountType));

        return $this->completeVerification($user, $created);
    }

    /**
     * @return array{0: User, 1: bool}
     */
    private function completeVerification(User $user, bool $created): array
    {
        if ($user->isBanned()) {
            throw new HttpException(
                403,
                'This account has been suspended.',
            );
        }

        if ($created) {
            event(new UserRegistered($user));
        }

        return [$user, $created];
    }

    /**
     * @param  \Closure(PhoneOtp): array{0: User, 1: bool}  $resolveUser
     * @return array{0: User, 1: bool}
     */
    private function verifyStoredCode(string $column, string $value, string $code, \Closure $resolveUser): array
    {
        $maxAttempts = $this->maxAttempts();

        $otp = PhoneOtp::query()
            ->where($column, $value)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        if ($otp === null || $otp->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => ['This code has expired. Request a new one.'],
            ]);
        }

        if ($otp->attempts >= $maxAttempts) {
            throw ValidationException::withMessages([
                'code' => ['Too many attempts. Request a new code.'],
            ]);
        }

        if (! Hash::check($code, $otp->code_hash)) {
            $otp->increment('attempts');

            throw ValidationException::withMessages([
                'code' => ['The code is incorrect. Please try again.'],
            ]);
        }

        return DB::transaction(function () use ($otp, $resolveUser) {
            // Guard against two devices submitting the same code at once.
            $consumed = PhoneOtp::query()
                ->whereKey($otp->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            if ($consumed === 0) {
                throw ValidationException::withMessages([
                    'code' => ['This code has already been used. Request a new one.'],
                ]);
            }

            return $resolveUser($otp);
        });
    }

    /**
     * @return array{0: User, 1: bool}
     */
    private function resolveUser(string $phone, ?string $accountType = null): array
    {
        $user = User::withTrashed()->byPhone($phone)->first();
        $created = false;

        if ($user === null) {
            try {
                $user = User::withTrashed()->create([
                    'phone' => $phone,
                    'account_type' => $accountType ?? User::ACCOUNT_TYPE_NORMAL,
                ]);
                $created = true;
            } catch (UniqueConstraintViolationException) {
                // A concurrent verification created the account first.
                $user = User::withTrashed()->byPhone($phone)->firstOrFail();
            }
        }

        if ($user->trashed()) {
            throw ValidationException::withMessages([
                'phone' => ['This account has been deleted. Contact support to restore it.'],
            ]);
        }

        $user->forceFill([
            'last_seen_at' => now(),
            'deactivated_at' => null,
        ])->save();

        return [$user, $created];
    }

    /**
     * Email login signs in existing accounts; when a pending registration row
     * carries a name, the verified address instead creates that account.
     *
     * @return array{0: User, 1: bool}
     */
    private function resolveUserByEmail(string $email, ?string $registrationName = null, ?string $accountType = null): array
    {
        $user = User::withTrashed()->byEmail($email)->first();
        $created = false;

        if ($user === null) {
            $name = trim((string) $registrationName);

            if (mb_strlen($name) < 2) {
                throw ValidationException::withMessages([
                    'email' => ['No account is registered with this email address.'],
                ]);
            }

            if (! config('atutu.security.registration_enabled', true)) {
                throw new HttpException(403, 'New registrations are currently closed.');
            }

            try {
                $user = User::withTrashed()->create([
                    'email' => $email,
                    'name' => $name,
                    'account_type' => $accountType ?? User::ACCOUNT_TYPE_NORMAL,
                ]);
                $created = true;
            } catch (UniqueConstraintViolationException) {
                // A concurrent verification registered the account first.
                $user = User::withTrashed()->byEmail($email)->firstOrFail();
            }
        }

        if ($user->trashed()) {
            throw ValidationException::withMessages([
                'email' => ['This account has been deleted. Contact support to restore it.'],
            ]);
        }

        $user->forceFill([
            'last_seen_at' => now(),
            'deactivated_at' => null,
        ])->save();

        return [$user, $created];
    }

    /**
     * Email delivery is a best-effort second channel: accounts without an
     * address are skipped and a mail failure never fails the OTP request.
     */
    private function sendEmailCopy(string $phone, string $code, int $ttl): void
    {
        $email = trim((string) User::query()->byPhone($phone)->value('email'));

        if ($email === '') {
            return;
        }

        try {
            Mail::to($email)->send(new OtpMail($code, max(1, (int) ceil($ttl / 60))));
        } catch (\Throwable $exception) {
            Log::warning('OTP email delivery failed.', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function fixedCode(): ?string
    {
        $code = trim((string) config('atutu.otp.fixed_code', ''));

        return $code === '' ? null : $code;
    }

    private function fixedCodeMatches(string $code): bool
    {
        $fixed = $this->fixedCode();

        return $fixed !== null && hash_equals($fixed, $code);
    }

    private function fallbackCode(): ?string
    {
        $code = trim((string) config('atutu.otp.fallback_code', ''));

        return $code === '' ? null : $code;
    }

    private function fallbackCodeMatches(string $code): bool
    {
        $fallback = $this->fallbackCode();

        return $fallback !== null && hash_equals($fallback, $code);
    }

    private function ttl(): int
    {
        return max(60, (int) config('atutu.otp.ttl', 300));
    }

    private function message(string $code, int $ttl): string
    {
        $template = (string) config(
            'atutu.otp.message',
            'Your {app} verification code is {code}. It expires in {minutes} minutes.',
        );

        return str_replace(
            ['{app}', '{code}', '{minutes}'],
            [(string) config('app.name', 'Atutu'), $code, (string) max(1, (int) ceil($ttl / 60))],
            $template,
        );
    }

    private function resendCooldown(): int
    {
        return max(1, (int) config('atutu.otp.resend_cooldown', 60));
    }

    private function maxAttempts(): int
    {
        return max(1, (int) config('atutu.otp.max_attempts', 5));
    }
}
