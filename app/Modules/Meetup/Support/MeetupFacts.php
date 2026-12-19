<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\MiniApps\Platform\PlatformEventBus;
use App\Modules\Users\Models\User;
use Throwable;

/**
 * The two facts Meetup tells the rest of the platform, and nothing else.
 *
 * A published event and a new member are the only things another app could usefully react
 * to — a wall post is between two people, not a platform event. Both are announced after the
 * write has committed and never inside the transaction, so a webhook receiver that is down
 * cannot make a group join fail. Failures are reported and dropped for the same reason.
 */
final class MeetupFacts
{
    public const EVENT_PUBLISHED = 'meetup.event.published';

    public const MEMBER_JOINED = 'meetup.member.joined';

    public function __construct(private readonly PlatformEventBus $events) {}

    public function eventPublished(MeetupEvent $event, User $actor): void
    {
        $this->announce(self::EVENT_PUBLISHED, [
            'event_id' => $event->id,
            'group_id' => $event->group_id,
            'title' => $event->title,
            'starts_at' => $event->starts_at?->toIso8601String(),
            'mode' => $event->mode,
            'city' => $event->city,
            'capacity' => $event->capacity,
        ], $actor);
    }

    public function memberJoined(MeetupGroup $group, MeetupGroupMember $membership): void
    {
        $this->announce(self::MEMBER_JOINED, [
            'group_id' => $group->id,
            'group_slug' => $group->slug,
            'category' => $group->category,
            'user_id' => $membership->user_id,
            'members_count' => (int) $group->members_count,
            'via' => $membership->invite_source ?? 'request',
        ], $membership->user ?? User::query()->find($membership->user_id));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function announce(string $name, array $payload, ?User $actor): void
    {
        try {
            $this->events->publish($name, $payload, $actor, 'meetup');
        } catch (Throwable $e) {
            report($e);
        }
    }
}
