<?php

namespace App\Modules\Bookings\Services;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\MiniApps\Platform\CapabilityBroker;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;

/**
 * Decides what one viewer is allowed to see of an event's broadcast.
 *
 * The feed itself belongs to the broadcaster — Atutu embeds or proxies their URL
 * rather than re-hosting a second copy of a show it does not own. What this service
 * owns is the door: the live window, the access tier the event was sold under and the
 * playback address that only leaves the API once the viewer has cleared both.
 */
final class EventLiveService
{
    public function __construct(private readonly CapabilityBroker $platform) {}

    /**
     * Everything one player screen needs, shaped so a client never has to derive
     * the live state from raw timestamps of its own.
     *
     * @return array<string, mixed>
     */
    public function viewFor(BookingEvent $event, ?User $viewer, ?Carbon $at = null): array
    {
        $at ??= now();
        $state = $event->liveState($at);
        $access = $this->accessFor($event, $viewer);
        $start = $event->live_starts_at ?? $event->starts_at;
        $end = $event->live_ends_at ?? $event->ends_at;

        return [
            'event_id' => (int) $event->id,
            'slug' => $event->slug,
            'title' => $event->title,
            'state' => $state,
            'live' => $state === BookingEvent::LIVE_STATE_LIVE,
            'access' => $event->live_access ?? BookingEvent::LIVE_ACCESS_FREE,
            'broadcaster' => $event->broadcaster_name,
            'starts_at' => $start?->toIso8601String(),
            'ends_at' => $end?->toIso8601String(),
            'seconds_to_start' => $state === BookingEvent::LIVE_STATE_SCHEDULED
                ? max(0, $at->diffInSeconds($start, false))
                : null,
            'allowed' => $access['allowed'],
            'denied_reason' => $access['reason'],
            'requires_login' => $access['requires_login'],
            'chat_enabled' => $state !== BookingEvent::LIVE_STATE_NONE
                && (bool) $event->live_chat_enabled,
            'realtime_channel' => $state === BookingEvent::LIVE_STATE_NONE
                ? null
                : 'event.'.$event->id.'.live',
            'playback_url' => $access['allowed'] ? $this->playbackUrl($event, $state) : null,
            'stream_kind' => $access['allowed'] ? $event->live_stream_kind : null,
        ];
    }

    /**
     * The one address the player is pointed at, chosen from the broadcast state so a
     * finished show falls back to the replay without the client guessing.
     */
    public function playbackUrl(BookingEvent $event, string $state): ?string
    {
        return $state === BookingEvent::LIVE_STATE_REPLAY
            ? $event->live_replay_url
            : $event->live_stream_url;
    }

    /**
     * @return array{allowed: bool, reason: string|null, requires_login: bool}
     */
    public function accessFor(BookingEvent $event, ?User $viewer): array
    {
        if (! $event->hasLiveStream()) {
            return ['allowed' => false, 'reason' => 'no_stream', 'requires_login' => $viewer === null];
        }

        $level = $event->live_access ?? BookingEvent::LIVE_ACCESS_FREE;

        // A free simulcast is what the broadcaster sold advertising against; asking
        // a viewer to log in for it would shrink the audience they paid for.
        if ($level === BookingEvent::LIVE_ACCESS_FREE) {
            return ['allowed' => true, 'reason' => null, 'requires_login' => false];
        }

        if ($viewer === null) {
            return ['allowed' => false, 'reason' => 'login_required', 'requires_login' => true];
        }

        if ($event->isOrganizer($viewer)) {
            return ['allowed' => true, 'reason' => null, 'requires_login' => false];
        }

        if ($level === BookingEvent::LIVE_ACCESS_MEMBERS && $this->isMember($viewer)) {
            return ['allowed' => true, 'reason' => null, 'requires_login' => false];
        }

        if ($this->holdsTicket($viewer, $event)) {
            return ['allowed' => true, 'reason' => null, 'requires_login' => false];
        }

        return [
            'allowed' => false,
            'reason' => $level === BookingEvent::LIVE_ACCESS_MEMBERS ? 'membership_required' : 'ticket_required',
            'requires_login' => false,
        ];
    }

    public function holdsTicket(User $user, BookingEvent $event): bool
    {
        return BookingTicket::query()
            ->where('booking_event_id', $event->id)
            ->where('user_id', $user->id)
            ->valid()
            ->exists();
    }

    /**
     * Standing is asked through the platform door rather than by reaching into the
     * membership module, so the operator can pause that connection without a deploy.
     */
    public function isMember(User $user): bool
    {
        $result = $this->platform->invoke('membership.check', [], $user, 'events');

        return $result->succeeded() && (bool) ($result->data['active'] ?? false);
    }

    /**
     * Who may join the realtime wall for this event.
     *
     * The socket authorises the same way the playback does, otherwise the results
     * would leak to the very audience the broadcast deal excludes.
     */
    public function canSubscribe(User $user, BookingEvent $event): bool
    {
        if ($user->isBanned()) {
            return false;
        }

        return $this->accessFor($event, $user)['allowed'];
    }
}
