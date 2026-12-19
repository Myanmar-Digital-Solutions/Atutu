<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Meetup\Models\MeetupPost;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who hears about what, and how often.
 *
 * Every call goes through the platform's notification service, so a Meetup notice lands in
 * the same inbox, broadcasts on the same channel and reaches the same push tokens as a
 * payment receipt — and every dedupe key carries a timestamp, because "the organiser moved
 * the start time twice in a minute" should be one badge, not two.
 */
final class MeetupNotifier
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * A new gathering tells the people who already joined the group — capped by the
     * service's fanout limit, which is exactly right for a 5,000-member interest group.
     */
    public function eventPublished(MeetupEvent $event): void
    {
        $this->send(
            $this->members($event->group_id, except: $event->organizer_user_id),
            'meetup.event_created',
            'New event in '.$this->groupName($event),
            $event->title,
            ['event_id' => $event->id, 'group_id' => $event->group_id],
            "event:{$event->id}:published",
        );
    }

    public function eventChanged(MeetupEvent $event, string $summary): void
    {
        $this->send(
            $this->attendees($event->id),
            'meetup.event_updated',
            'Something changed: '.$event->title,
            $summary,
            ['event_id' => $event->id, 'group_id' => $event->group_id],
            'event:'.$event->id.':updated:'.now()->timestamp,
        );
    }

    public function eventCancelled(MeetupEvent $event, ?string $reason): void
    {
        $this->send(
            $this->attendees($event->id),
            'meetup.event_cancelled',
            'Cancelled: '.$event->title,
            $reason ?: 'The organiser had to call this one off.',
            ['event_id' => $event->id, 'group_id' => $event->group_id],
            "event:{$event->id}:cancelled",
        );
    }

    /**
     * @param  list<int>  $organiserIds
     */
    public function joinRequested(MeetupGroup $group, User $applicant, array $organiserIds, bool $isInvite = false): void
    {
        $this->send(
            $organiserIds,
            $isInvite ? 'meetup.invite_sent' : 'meetup.join_requested',
            $isInvite
                ? 'You were invited to '.$group->name
                : $applicant->name.' wants to join '.$group->name,
            $applicant->name.($isInvite ? ' was invited.' : ' asked to join.'),
            ['group_id' => $group->id, 'user_id' => $applicant->id],
            'group:'.$group->id.':request:'.$applicant->id.':'.now()->timestamp,
        );
    }

    public function membershipDecided(MeetupGroup $group, User $member, bool $approved): void
    {
        $this->send(
            [$member->id],
            'meetup.join_decided',
            $approved ? 'You joined '.$group->name : 'Not this time for '.$group->name,
            $approved
                ? 'Welcome — have a look at what is coming up.'
                : 'The organisers did not approve the request.',
            ['group_id' => $group->id],
            'group:'.$group->id.':decision:'.$member->id,
        );
    }

    /**
     * A reply on the wall tells the person being answered and, on an event thread, the
     * organiser too — but never twice when they are the same person.
     */
    public function postReplied(MeetupPost $post, User $author): void
    {
        $parent = $post->parent_id === null ? null : MeetupPost::find($post->parent_id);

        $targets = collect()
            ->push($parent?->author_user_id)
            ->push($post->event_id === null ? null : $post->event?->organizer_user_id)
            ->filter(fn (?int $id): bool => $id !== null && $id !== $author->id)
            ->unique();

        if ($targets->isEmpty()) {
            return;
        }

        $group = $post->group ?? $post->event?->group;

        $this->send(
            $targets->all(),
            'meetup.post_reply',
            $author->name.' replied',
            Str::limit($post->body !== '' ? $post->body : 'shared a photo', 120),
            [
                'group_id' => $post->group_id ?? $group?->id,
                'event_id' => $post->event_id,
                'post_id' => $post->id,
            ],
            'post:'.$post->id.':reply',
        );
    }

    /**
     * @param  Collection<int, int>|list<int>  $ids
     * @param  array<string, mixed>  $data
     */
    private function send(iterable $ids, string $type, string $title, ?string $body, array $data, string $dedupeKey): void
    {
        $recipients = Collection::make($ids)
            ->filter(fn ($id): bool => (int) $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($recipients !== []) {
            $this->notifications->notifyMany($recipients, $type, $title, $body, $data, $dedupeKey);
        }
    }

    /**
     * @return list<int>
     */
    private function members(?int $groupId, ?int $except = null): array
    {
        if ($groupId === null) {
            return [];
        }

        return MeetupGroupMember::query()
            ->where('group_id', $groupId)
            ->where('status', MeetupGroupMember::STATUS_ACTIVE)
            ->where('user_id', '!=', $except)
            ->pluck('user_id')
            ->all();
    }

    /**
     * Everyone who said they are coming, plus whoever bookmarked it.
     *
     * @return list<int>
     */
    private function attendees(int $eventId): array
    {
        return MeetupEventResponse::query()
            ->where('event_id', $eventId)
            ->where(fn ($query) => $query
                ->whereIn('status', [MeetupEventResponse::STATUS_GOING, MeetupEventResponse::STATUS_WAITLIST])
                ->orWhere('is_saved', true))
            ->pluck('user_id')
            ->all();
    }

    private function groupName(MeetupEvent $event): string
    {
        return $event->group?->name ?? 'your group';
    }
}
