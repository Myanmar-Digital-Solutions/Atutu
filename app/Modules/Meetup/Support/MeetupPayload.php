<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Meetup\Models\MeetupPost;
use App\Modules\Meetup\Models\MeetupPostReaction;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The array shapes every Meetup endpoint answers with.
 *
 * One place on purpose: the group card on the feed, the header on the wall and the row
 * in the organiser's roster must not disagree about what a private group exposes, so
 * each of them calls through here and passes the viewer.
 */
final class MeetupPayload
{
    public function __construct(private readonly MeetupPhotoStorage $photos) {}

    /**
     * @return array<string, mixed>
     */
    public function group(MeetupGroup $group, ?User $viewer, bool $full = false): array
    {
        $member = MeetupAccess::membership($group, $viewer);
        $manages = MeetupAccess::manages($group, $viewer);

        $payload = [
            'id' => $group->id,
            'slug' => $group->slug,
            'name' => $group->name,
            'name_myanmar' => $group->name_myanmar,
            'category' => $group->category,
            'category_name' => MeetupCategories::find($group->category)['name'] ?? $group->category,
            'icon' => MeetupCategories::find($group->category)['icon'] ?? 'users',
            'tags' => $group->tags ?? [],
            'city' => $group->city,
            'distance_km' => isset($group->distance_km) ? (float) $group->distance_km : null,
            'timezone' => $group->timezone,
            'cover_image' => $this->photos->url($group->cover_image),
            'theme_color' => $group->theme_color,
            'members_count' => (int) $group->members_count,
            'events_count' => (int) $group->events_count,
            'visibility' => $group->visibility,
            'join_policy' => $group->join_policy,
            'post_policy' => $group->post_policy,
            'is_featured' => (bool) $group->is_featured,
            'status' => $group->status,
            'is_member' => $member?->isActive() ?? false,
            'is_pending' => $member?->status === MeetupGroupMember::STATUS_PENDING,
            'is_banned' => $member?->status === MeetupGroupMember::STATUS_BANNED,
            'can_manage' => $manages,
            'can_post' => MeetupAccess::canPost($group, $viewer),
        ];

        if (! $full) {
            return $payload;
        }

        return $payload + [
            'about' => $group->about,
            'latitude' => $group->latitude === null ? null : (float) $group->latitude,
            'longitude' => $group->longitude === null ? null : (float) $group->longitude,
            'views_count' => (int) $group->views_count,
            'owner' => $this->person($group->owner),
            'pending_count' => $manages
                ? $group->members()->where('status', MeetupGroupMember::STATUS_PENDING)->count()
                : 0,
            'next_event' => $this->event(
                $group->events()->published()->upcoming()->orderBy('starts_at')->first(),
                $viewer,
                withGroup: false,
            ),
        ];
    }

    /**
     * @param  Collection<int, MeetupEvent>  $events
     * @return list<array<string, mixed>>
     */
    public function events(Collection $events, ?User $viewer): array
    {
        return $events
            ->map(fn (MeetupEvent $event): array => $this->event($event, $viewer))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, MeetupGroup>  $groups
     * @return list<array<string, mixed>>
     */
    public function groups(Collection $groups, ?User $viewer): array
    {
        return $groups
            ->map(fn (MeetupGroup $group): array => $this->group($group, $viewer))
            ->values()
            ->all();
    }

    /**
     * A list card carries an excerpt of the blurb and the detail screen the whole thing: a
     * feed of forty events with a long description each is a megabyte nobody reads on a
     * rural connection, and the card only ever paints two lines of it.
     *
     * @return array<string, mixed>|null
     */
    public function event(?MeetupEvent $event, ?User $viewer, bool $withGroup = true, bool $full = false): ?array
    {
        if ($event === null) {
            return null;
        }

        $response = $viewer === null ? null : MeetupEventResponse::query()
            ->where('event_id', $event->id)
            ->where('user_id', $viewer->id)
            ->first();

        return [
            'id' => $event->id,
            'group_id' => $event->group_id,
            'group' => $withGroup ? $this->group($event->group, $viewer) : null,
            'title' => $event->title,
            'title_myanmar' => $event->title_myanmar,
            'description' => $full
                ? $event->description
                : Str::limit(trim((string) $event->description), 220),
            'description_is_excerpt' => ! $full && Str::length(trim((string) $event->description)) > 220,
            'category' => $event->category ?? $event->group?->category,
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            // The clock the locals read, beside the instant. A browser can project an instant
            // through Intl, a phone cannot, and a zone name is not something either of them may
            // guess an offset from — daylight saving exists.
            'starts_at_local' => $this->wallClock($event->starts_at, $event->timezone),
            'ends_at_local' => $this->wallClock($event->ends_at, $event->timezone),
            'timezone' => $event->timezone,
            'mode' => $event->mode,
            'is_online' => $event->mode !== MeetupEvent::MODE_IN_PERSON,
            'online_url' => $event->online_url,
            'venue_name' => $event->venue_name,
            'venue_address' => $event->venue_address,
            'city' => $event->city,
            'latitude' => $event->latitude === null ? null : (float) $event->latitude,
            'longitude' => $event->longitude === null ? null : (float) $event->longitude,
            'cover_image' => $this->photos->url($event->cover_image),
            'capacity' => $event->capacity === null ? null : (int) $event->capacity,
            'spots_left' => $event->spotsLeft(),
            'is_full' => $event->isFull(),
            'attendees_count' => (int) $event->attendees_count,
            'interested_count' => (int) $event->interested_count,
            'waitlist_count' => (int) $event->waitlist_count,
            'max_guests_per_member' => (int) $event->max_guests_per_member,
            'contact_note' => $event->contact_note,
            'ticket_event_id' => $event->ticket_event_id,
            'status' => $event->status,
            'cancelled_at' => $event->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $event->cancellation_reason,
            'is_past' => $event->isPast(),
            'accepts_responses' => $event->acceptResponses(),
            'response_deadline' => $event->responseDeadline()?->toIso8601String(),
            'organizer' => $this->person($event->organizer),
            'distance_km' => isset($event->distance_km) ? (float) $event->distance_km : null,
            'my_response' => $response === null ? null : [
                'status' => $response->status,
                'guests' => (int) $response->guests,
                'note' => $response->note,
                'is_saved' => (bool) $response->is_saved,
                'responded_at' => $response->responded_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * Threads: top-level posts with their replies attached, blocked authors already gone.
     *
     * @param  Collection<int, MeetupPost>  $posts
     * @return list<array<string, mixed>>
     */
    public function posts(Collection $posts, ?User $viewer): array
    {
        $hidden = $this->hiddenAuthors($posts, $viewer);

        return $posts
            ->map(fn (MeetupPost $post): ?array => $this->post($post, $viewer, $hidden))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, MeetupPost>  $posts
     * @return Collection<int, int>
     */
    private function hiddenAuthors(Collection $posts, ?User $viewer): Collection
    {
        if ($viewer === null) {
            return Collection::make();
        }

        // `concat`, not `push` — pushing onto `$post->replies` would append the parent to the
        // relation collection Eloquent has cached on the model, so the thread would then
        // contain itself and every render of it would recurse forever.
        $people = $posts
            ->flatMap(fn (MeetupPost $post): Collection => $post->replies->concat([$post])->pluck('author')->filter())
            ->values();

        $kept = MeetupAccess::withoutBlocked($viewer, Collection::make($people->unique(fn (User $p): int => $p->id)->values()->all()));

        return Collection::make($people->pluck('id')->unique()->all())->diff($kept->pluck('id'));
    }

    /**
     * @param  Collection<int, int>  $hidden
     * @return array<string, mixed>|null
     */
    private function post(MeetupPost $post, ?User $viewer, Collection $hidden): ?array
    {
        if ($post->author_user_id !== null && $hidden->contains($post->author_user_id) && ! $post->isRemoved()) {
            return null;
        }

        $removed = $post->isRemoved();
        $reactions = $post->relationLoaded('reactions')
            ? $post->reactions
            : MeetupPostReaction::query()->where('post_id', $post->id)->get(['user_id', 'reaction']);

        return [
            'id' => $post->id,
            'group_id' => $post->group_id,
            'event_id' => $post->event_id,
            'parent_id' => $post->parent_id,
            'author' => $removed ? null : $this->person($post->author),
            'body' => $removed ? null : $post->body,
            'removed' => $removed,
            'media' => $removed
                ? []
                : collect($post->media ?? [])
                    ->map(fn ($path): ?string => is_string($path) ? $this->photos->url($path) : null)
                    ->filter()
                    ->values()
                    ->all(),
            'is_pinned' => (bool) $post->is_pinned,
            'reactions' => $removed
                ? []
                : $reactions->countBy(fn (MeetupPostReaction $row): string => $row->reaction)->map(fn (int $n): int => $n)->all(),
            'my_reactions' => $viewer === null || $removed
                ? []
                : $reactions->where('user_id', $viewer->id)->pluck('reaction')->all(),
            'can_moderate' => $this->canModerate($post, $viewer),
            'created_at' => $post->created_at?->toIso8601String(),
            'replies' => $post->relationLoaded('replies')
                ? array_values(array_filter(array_map(
                    fn (MeetupPost $reply): ?array => $this->post($reply, $viewer, $hidden),
                    $post->replies->all(),
                )))
                : [],
            'replies_count' => $post->relationLoaded('replies') ? $post->replies->count() : 0,
        ];
    }

    private function canModerate(MeetupPost $post, ?User $viewer): bool
    {
        if ($viewer === null) {
            return false;
        }

        if ($post->author_user_id === $viewer->id) {
            return true;
        }

        $group = $post->event_id !== null ? $post->event?->group : ($post->group ?? MeetupGroup::find($post->group_id));

        return $group !== null && MeetupAccess::manages($group, $viewer);
    }

    /**
     * A moment as written on a wall in the place it happens: `2027-01-15T17:30:00`, offset-free.
     */
    private function wallClock(?Carbon $moment, ?string $zone): ?string
    {
        if ($moment === null) {
            return null;
        }

        try {
            return $moment->copy()->timezone($zone ?: config('app.timezone'))->format('Y-m-d\TH:i:s');
        } catch (\TimeZoneException) {
            // A zone that PHP has never heard of leaves the instant alone rather than lying about
            // the clock; the client still has `starts_at` and the zone name to say something with.
            return $moment->format('Y-m-d\TH:i:s');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function person(?User $person): ?array
    {
        if ($person === null) {
            return null;
        }

        return [
            'id' => $person->id,
            'name' => $person->name,
            'username' => $person->username,
            'avatar_url' => $person->avatar_url,
        ];
    }

    /**
     * @param  Collection<int, MeetupGroupMember>  $rows
     * @return list<array<string, mixed>>
     */
    public function roster(Collection $rows, ?User $viewer): array
    {
        $people = $rows->pluck('user')->filter()->values();
        $kept = $viewer === null
            ? Collection::make($people->all())
            : MeetupAccess::withoutBlocked($viewer, Collection::make($people->all()));

        return $rows
            ->filter(fn (MeetupGroupMember $row): bool => $kept->contains(fn (User $person): bool => $person->id === $row->user_id))
            // `id` is the membership row, not the member: decide/role/remove all address the row.
            ->map(fn (MeetupGroupMember $row): array => [
                'id' => $row->id,
                'user_id' => $row->user_id,
                'role' => $row->role,
                'status' => $row->status,
                'message' => $row->status === MeetupGroupMember::STATUS_PENDING ? $row->message : null,
                'invite_source' => $row->invite_source,
                'joined_at' => $row->joined_at?->toIso8601String(),
                'decided_at' => $row->decided_at?->toIso8601String(),
                'person' => $this->person($row->user),
            ])
            ->values()
            ->all();
    }
}
