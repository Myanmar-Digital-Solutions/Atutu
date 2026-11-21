<?php

namespace App\Modules\Wallet\Services;

use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class WalletSecurityService
{
    private const MAX_ATTEMPTS = 5;

    private const LOCKOUT_MINUTES = 15;

    public function setPin(User $user, string $pin, ?string $currentPin = null): void
    {
        if ($user->hasWalletPin()) {
            $this->assertCurrent($user, $currentPin);
        }

        $this->assertFormat($pin);

        $user->forceFill([
            'wallet_pin_hash' => Hash::make($pin),
            'wallet_pin_set_at' => now(),
        ])->save();
    }

    public function changePin(User $user, string $currentPin, string $pin): void
    {
        $this->assertCurrent($user, $currentPin);
        $this->assertFormat($pin);

        $user->forceFill([
            'wallet_pin_hash' => Hash::make($pin),
            'wallet_pin_set_at' => now(),
        ])->save();
    }

    public function removePin(User $user, string $pin): void
    {
        $this->assertCurrent($user, $pin);

        $user->forceFill([
            'wallet_pin_hash' => null,
            'wallet_pin_set_at' => null,
        ])->save();
    }

    /**
     * PINs are optional. When one is configured every money movement that
     * leaves the wallet must present it.
     */
    public function verify(User $user, ?string $pin): void
    {
        if (! $user->hasWalletPin()) {
            return;
        }

        $this->assertNotLockedOut($user);

        if (! is_string($pin) || ! Hash::check($pin, (string) $user->wallet_pin_hash)) {
            $this->recordFailedAttempt($user);

            throw ValidationException::withMessages([
                'pin' => ['The transaction PIN is incorrect.'],
            ]);
        }

        Cache::forget($this->failureKey($user));
    }

    /**
     * @return array{pin_set: bool, set_at: ?string}
     */
    public function status(User $user): array
    {
        return [
            'pin_set' => $user->hasWalletPin(),
            'set_at' => optional($user->wallet_pin_set_at)->toIso8601String(),
        ];
    }

    private function assertCurrent(User $user, ?string $pin): void
    {
        $this->assertNotLockedOut($user);

        if (! is_string($pin) || ! Hash::check($pin, (string) $user->wallet_pin_hash)) {
            $this->recordFailedAttempt($user);

            throw ValidationException::withMessages([
                'current_pin' => ['The current transaction PIN is incorrect.'],
            ]);
        }

        Cache::forget($this->failureKey($user));
    }

    private function assertNotLockedOut(User $user): void
    {
        $until = Cache::get($this->lockKey($user));

        if (is_int($until) && $until > now()->timestamp) {
            $minutes = (int) ceil(($until - now()->timestamp) / 60);

            throw ValidationException::withMessages([
                'pin' => ['Too many incorrect PIN attempts. Try again in '.$minutes.' minute'.($minutes === 1 ? '' : 's').'.'],
            ]);
        }
    }

    private function recordFailedAttempt(User $user): void
    {
        $failures = (int) Cache::get($this->failureKey($user), 0) + 1;

        if ($failures >= self::MAX_ATTEMPTS) {
            Cache::put($this->lockKey($user), now()->addMinutes(self::LOCKOUT_MINUTES)->timestamp, now()->addMinutes(self::LOCKOUT_MINUTES));
            Cache::forget($this->failureKey($user));

            return;
        }

        Cache::put($this->failureKey($user), $failures, now()->addMinutes(self::LOCKOUT_MINUTES));
    }

    private function failureKey(User $user): string
    {
        return 'wallet-pin-failures:'.$user->id;
    }

    private function lockKey(User $user): string
    {
        return 'wallet-pin-lockout:'.$user->id;
    }

    private function assertFormat(string $pin): void
    {
        if (! preg_match('/^\d{4,6}$/', $pin)) {
            throw ValidationException::withMessages([
                'pin' => ['The PIN must be 4 to 6 digits.'],
            ]);
        }

        if (count(array_unique(str_split($pin))) < 2
            || str_contains('0123456789', $pin)
            || str_contains('9876543210', $pin)) {
            throw ValidationException::withMessages([
                'pin' => ['Choose a less predictable PIN.'],
            ]);
        }
    }
}
