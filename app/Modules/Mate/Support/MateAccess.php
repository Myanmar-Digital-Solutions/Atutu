<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Models\MateProfile;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * The single door every Mate write walks through.
 *
 * Three things are decided here and nowhere else: whether the vertical exists on this install,
 * whether this particular member may reach this particular stranger, and whether they have
 * spent their allowance for the window. Leaving the third one in the controllers is how a
 * social app ends up with nine different answers to "how many likes per hour".
 */
final class MateAccess
{
    public function __construct(private readonly UserPrivacyService $privacy) {}

    public static function enabled(): bool
    {
        return (bool) config('atutu.mate.enabled', true);
    }

    /**
     * Enabled in config *and* switched on in the launcher registry.
     *
     * The registry row is what an operator actually toggles; `atutu.mate.enabled` is the deploy
     * kill switch. Honouring only the config file would let the admin panel turn Mate off while
     * the API kept serving it.
     */
    public function available(): bool
    {
        if (! self::enabled()) {
            return false;
        }

        $tile = MiniApp::query()->where('slug', 'mate')->first();

        return $tile === null || (bool) $tile->is_active;
    }

    public function assertAvailable(): void
    {
        abort_unless($this->available(), 404, 'Mate is not available on this install.');
    }

    /**
     * The caller's own Mate profile, created on first entry.
     */
    public function profile(User $user): MateProfile
    {
        $profile = MateProfile::forUser($user->id);

        // Seen-ness is what the deck sorts on, so the write belongs on any read path that a
        // member actually touches — not on a heartbeat a closed app never sends.
        if ($profile->last_seen_at === null || $profile->last_seen_at->lt(now()->subMinutes(5))) {
            $profile->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $profile;
    }

    /**
     * Whether `$viewer` may be shown `$target` at all.
     *
     * A blocked pair is invisible in both directions, and a member who hid themselves is only
     * reachable through a match that already exists. This is deliberately not a Gate: there is
     * no policy object to authorise against, only two people and a set of edges between them.
     */
    public function maySee(User $viewer, User $target): bool
    {
        if ($viewer->is($target)) {
            return false;
        }

        if ($target->isDeactivated() || $target->isBanned()) {
            return false;
        }

        return ! $this->privacy->blockedBetween($viewer, $target);
    }

    /**
     * @param  array{key: string, limit: int, seconds: int}  $bucket
     */
    public function reserve(User $user, string $key, int $limit, int $seconds, string $message): void
    {
        $bucket = 'mate:'.$key.':'.$user->id;

        if (RateLimiter::tooManyAttempts($bucket, max(1, $limit))) {
            throw ValidationException::withMessages(['mate' => [$message]]);
        }

        RateLimiter::hit($bucket, max(1, $seconds));
    }

    /**
     * The limits every Mate screen quotes to its user before they hit them.
     *
     * @return array<string, array{limit: int, window: int}>
     */
    public function terms(): array
    {
        return [
            'swipes' => [
                'limit' => max(1, (int) config('atutu.mate.daily_swipes', 100)),
                'window' => 86400,
            ],
            'voice' => [
                'limit' => max(1, (int) config('atutu.mate.voice_calls_per_hour', 12)),
                'window' => 3600,
            ],
            'rooms' => [
                'limit' => max(1, (int) config('atutu.mate.rooms_per_day', 5)),
                'window' => 86400,
            ],
            'posts' => [
                'limit' => max(1, (int) config('atutu.mate.posts_per_hour', 10)),
                'window' => 3600,
            ],
            'messages' => [
                'limit' => max(1, (int) config('atutu.mate.room_messages_per_minute', 12)),
                'window' => 60,
            ],
        ];
    }

    /**
     * A word list that turns "keep a stranger room readable" from a hope into a rule.
     *
     * Empty config means the filter is off; the check returns the text unchanged rather than
     * null so callers never have to branch on the feature flag.
     */
    public function moderate(?string $text): ?string
    {
        $text = $text === null ? null : trim($text);

        if ($text === null || $text === '') {
            return null;
        }

        $blocked = (array) config('atutu.mate.blocked_words', []);

        foreach ($blocked as $word) {
            $word = trim((string) $word);

            if ($word !== '' && mb_stripos($text, $word) !== false) {
                throw ValidationException::withMessages([
                    'body' => ['That wording is not allowed in Mate.']],
                );
            }
        }

        return $text;
    }
}
