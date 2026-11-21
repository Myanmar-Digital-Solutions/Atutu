<?php

namespace App\Modules\Security\Support;

use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Users\Models\User;

/**
 * Proves, against real rows, that the configured blind-index key still
 * matches the hashes stored in the database.
 *
 * Rotating the key (or APP_KEY, which falls back as the key source) makes
 * every phone/username/email lookup miss without raising an error, locking
 * every user out. This check turns that silent failure into a loud one.
 */
final class BlindIndexGuard
{
    /**
     * @return string|null Human-readable problem, or null when the key matches.
     */
    public static function problem(): ?string
    {
        $candidates = User::query()
            ->whereNotNull('phone_index')
            ->orderBy('id')
            ->limit(10)
            ->get(['id', 'phone', 'phone_index']);

        foreach ($candidates as $user) {
            try {
                $phone = $user->phone;
            } catch (\Throwable) {
                return 'PII decryption failed for user '.$user->id.'. APP_KEY may have changed.';
            }

            $expected = BlindIndex::phone($phone);

            if ($expected === null) {
                continue;
            }

            $stored = (string) $user->getRawOriginal('phone_index');

            if (! hash_equals($stored, $expected)) {
                return 'Stored blind index does not match the configured key (user '.$user->id.'). '
                    .'Run identity:reindex with the intended key before rotating it.';
            }

            return null;
        }

        return null;
    }
}
