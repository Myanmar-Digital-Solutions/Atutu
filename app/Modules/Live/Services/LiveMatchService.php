<?php

namespace App\Modules\Live\Services;

use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Models\LiveViewEvent;
use App\Modules\MiniApps\Platform\CapabilityBroker;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Decides what one viewer may see of a broadcast match.
 *
 * The camera belongs to somebody else: `feed_url` is the broadcaster's own page or
 * playlist and Atutu never re-hosts a match it has no rights to. What this service
 * owns is the door — the on-air window, the access tier, the count of heads in the
 * room and the playback address that only leaves the API once the viewer has cleared it.
 */
final class LiveMatchService
{
    public function __construct(private readonly CapabilityBroker $platform) {}

    /**
     * Everything one player screen needs, shaped so a client never derives the live
     * state from raw timestamps of its own.
     *
     * @return array<string, mixed>
     */
    public function viewFor(LiveMatch $match, ?User $viewer, ?Carbon $at = null): array
    {
        $at ??= now();
        $state = $match->state($at);
        $access = $this->accessFor($match, $viewer);

        return [
            'id' => (int) $match->id,
            'slug' => $match->slug,
            'title' => $match->title,
            'title_myanmar' => $match->title_myanmar,
            'sport' => $match->sport,
            'sport_label' => $this->sportLabel($match->sport),
            'competition' => $match->competition,
            'stage' => $match->stage,
            'teams' => array_values(array_filter([$match->contestant_a, $match->contestant_b])),
            'score' => $access['allowed'] || $state === LiveMatch::STATE_RESULT
                ? $match->scoreLine()
                : null,
            'venue' => $match->venue,
            'city' => $match->city,
            'cover_image_url' => $match->cover_image_url,
            'is_featured' => (bool) $match->is_featured,
            'starts_at' => $match->starts_at?->toIso8601String(),
            'ends_at' => $match->ends_at?->toIso8601String(),
            'state' => $state,
            'live' => $state === LiveMatch::STATE_LIVE,
            'broadcaster' => $match->broadcaster_name,
            'access' => $match->access ?? LiveMatch::ACCESS_FREE,
            'allowed' => $access['allowed'],
            'denied_reason' => $access['reason'],
            'requires_login' => $access['requires_login'],
            'seconds_to_kickoff' => $state === LiveMatch::STATE_SCHEDULED
                ? $match->secondsToKickoff($at)
                : null,
            'playback_url' => $access['allowed'] ? $this->playbackUrl($match, $state) : null,
            'feed_kind' => $access['allowed'] ? $match->feed_kind : null,
            'views_count' => (int) $match->views_count,
            'watching_now' => $state === LiveMatch::STATE_LIVE ? $this->watchingNow($match, $at) : 0,
            'realtime_channel' => $state === LiveMatch::STATE_NONE
                ? null
                : 'live.'.$match->id.'.air',
            'event_slug' => $match->bookingEvent?->slug,
            'event_title' => $match->bookingEvent?->title,
        ];
    }

    /**
     * The single address the player is pointed at, so a match that has gone falls back
     * to its replay without the client guessing.
     */
    public function playbackUrl(LiveMatch $match, string $state): ?string
    {
        return match ($state) {
            LiveMatch::STATE_REPLAY => $match->replay_url,
            LiveMatch::STATE_RESULT, LiveMatch::STATE_NONE => null,
            default => $match->feed_url,
        };
    }

    /**
     * @return array{allowed: bool, reason: string|null, requires_login: bool}
     */
    public function accessFor(LiveMatch $match, ?User $viewer): array
    {
        if (! $match->hasFeed()) {
            return ['allowed' => false, 'reason' => 'no_feed', 'requires_login' => $viewer === null];
        }

        $level = $match->access ?? LiveMatch::ACCESS_FREE;

        // A free-to-air match is what the broadcaster sold its advertising against;
        // making a viewer sign in for it would shrink the audience they paid for.
        if ($level === LiveMatch::ACCESS_FREE) {
            return ['allowed' => true, 'reason' => null, 'requires_login' => false];
        }

        if ($viewer === null) {
            return ['allowed' => false, 'reason' => 'login_required', 'requires_login' => true];
        }

        if ($this->isMember($viewer)) {
            return ['allowed' => true, 'reason' => null, 'requires_login' => false];
        }

        return ['allowed' => false, 'reason' => 'membership_required', 'requires_login' => false];
    }

    /**
     * Standing is asked through the platform door rather than by reaching into the
     * membership module, so an operator can pause that connection without a deploy.
     */
    public function isMember(User $user): bool
    {
        $result = $this->platform->invoke('membership.check', [], $user, 'live');

        return $result->succeeded() && (bool) ($result->data['active'] ?? false);
    }

    /**
     * Who may join the realtime feed for this match. The socket authorises exactly the
     * way playback does, or a members-only feed would leak its score line to everyone.
     */
    public function canSubscribe(User $user, LiveMatch $match): bool
    {
        if ($user->isBanned()) {
            return false;
        }

        return $this->accessFor($match, $user)['allowed'];
    }

    /**
     * Count a viewer into the room, once per member per window. The ledger row is the
     * evidence behind `views_count`, so a refresh-happy client cannot inflate a number
     * an operator quotes to a broadcaster.
     */
    public function recordView(LiveMatch $match, ?User $viewer, Request $request): bool
    {
        $window = max(1, (int) config('atutu.live_hub.view_window_minutes', 30));
        $since = now()->subMinutes($window);

        $already = LiveViewEvent::query()
            ->where('live_match_id', $match->id)
            ->where('created_at', '>=', $since)
            ->when($viewer !== null, fn ($query) => $query->where('user_id', $viewer->id))
            ->when($viewer === null, fn ($query) => $query->where('ip_hash', $this->ipHash($request)))
            ->exists();

        if ($already) {
            return false;
        }

        $state = $match->state();
        $kind = $state === LiveMatch::STATE_REPLAY ? LiveViewEvent::KIND_REPLAY : LiveViewEvent::KIND_WATCH;

        LiveViewEvent::query()->create([
            'live_match_id' => $match->id,
            'user_id' => $viewer?->id,
            'ip_hash' => $this->ipHash($request),
            'kind' => $kind,
        ]);

        $match->increment('views_count');

        return true;
    }

    /**
     * Heads in the room right now, counted from the ledger rather than trusted from a
     * client's own claim. A signed-in viewer is counted once however many matches they
     * refresh; an anonymous one is counted per feed address.
     */
    public function watchingNow(LiveMatch $match, ?Carbon $at = null): int
    {
        $since = ($at ?? now())->subMinutes(max(1, (int) config('atutu.live_hub.watching_window_minutes', 5)));

        $signedIn = LiveViewEvent::query()
            ->where('live_match_id', $match->id)
            ->where('kind', LiveViewEvent::KIND_WATCH)
            ->where('created_at', '>=', $since)
            ->whereNotNull('user_id')
            ->distinct()
            ->count('user_id');

        $anonymous = LiveViewEvent::query()
            ->where('live_match_id', $match->id)
            ->where('kind', LiveViewEvent::KIND_WATCH)
            ->where('created_at', '>=', $since)
            ->whereNull('user_id')
            ->count();

        return $signedIn + $anonymous;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sports(): array
    {
        return array_map(fn (string $sport): array => [
            'key' => $sport,
            'label' => $this->sportLabel($sport),
        ], LiveMatch::SPORTS);
    }

    public function sportLabel(string $sport): string
    {
        return match ($sport) {
            LiveMatch::SPORT_FOOTBALL => 'Football',
            LiveMatch::SPORT_BASKETBALL => 'Basketball',
            LiveMatch::SPORT_BOXING => 'Boxing',
            LiveMatch::SPORT_MMA => 'MMA',
            LiveMatch::SPORT_UFC => 'UFC',
            LiveMatch::SPORT_LETHWEI => 'Lethwei',
            LiveMatch::SPORT_ESPORTS => 'Esports',
            LiveMatch::SPORT_TENNIS => 'Tennis',
            LiveMatch::SPORT_CRICKET => 'Cricket',
            default => 'Other sport',
        };
    }

    private function ipHash(Request $request): ?string
    {
        $ip = $request->ip();

        return $ip === null ? null : hash('sha256', $ip.'|'.(string) config('app.key'));
    }
}
