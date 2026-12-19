<?php

namespace App\Modules\Meetup\Http\Controllers;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Meetup\Support\MeetupAccess;
use App\Modules\Meetup\Support\MeetupCategories;
use App\Modules\Meetup\Support\MeetupCounters;
use App\Modules\Meetup\Support\MeetupDefaults;
use App\Modules\Meetup\Support\MeetupFacts;
use App\Modules\Meetup\Support\MeetupNotifier;
use App\Modules\Meetup\Support\MeetupPayload;
use App\Modules\Meetup\Support\MeetupPhotoStorage;
use App\Modules\Meetup\Support\MeetupRsvps;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Uploads\UploadRules;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Scheduling and the seat list: the two things an organiser actually touches.
 *
 * A response goes through MeetupRsvps so the counters and the waitlist move inside one
 * transaction; everything on this screen reads those counters, so a second writer that
 * updated them in place would make the capacity chip lie.
 */
class MeetupEventController extends Controller
{
    public function __construct(
        private readonly MeetupPayload $payload,
        private readonly MeetupRsvps $rsvps,
        private readonly MeetupCounters $counters,
        private readonly MeetupNotifier $notifier,
        private readonly MeetupPhotoStorage $photos,
        private readonly MeetupFacts $facts,
        private readonly AuditLogger $audit,
    ) {}

    public function show(Request $request, MeetupEvent $event): JsonResponse
    {
        $user = $request->user();
        $this->assertReadable($event, $user);

        $posts = $event->posts()->topLevel()->visible()->with(['author', 'replies.author', 'reactions'])
            ->orderByDesc('is_pinned')->latest('id')->limit(30)->get();

        return response()->json([
            'event' => $this->payload->event($event->load('group', 'organizer'), $user, full: true),
            'posts' => $this->payload->posts($posts, $user),
            'going' => $this->attendeeRows($event, $user, MeetupEventResponse::STATUS_GOING, 40),
            'waitlist' => $this->attendeeRows($event, $user, MeetupEventResponse::STATUS_WAITLIST, 20),
            'can_manage' => $this->manages($event, $user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate($this->rules(creating: true));

        $group = MeetupGroup::query()->whereKey($validated['group_id'])->firstOrFail();

        MeetupAccess::assertCanRead($group, $user);
        abort_unless($this->maySchedule($group, $user), 403, 'Only organisers can schedule events here.');
        $zone = $this->zoneOf($validated);
        $this->assertTimes($validated, zone: $zone);

        $event = MeetupEvent::create([
            ...collect(MeetupDefaults::withoutBlanks($validated, self::INHERITABLE))->except(['group_id', 'cover', 'cover_image'])->all(),
            'group_id' => $group->id,
            'organizer_user_id' => $user->id,
            'cover_image' => $this->cover($request, $validated),
            'starts_at' => $this->moment($validated['starts_at'], $zone),
            'ends_at' => $this->moment($validated['ends_at'] ?? null, $zone),
            'timezone' => $zone,
            // Written out rather than left to the column default: the create response echoes the
            // model in memory, and a model that never saw the key would answer with a null where
            // the row holds `in_person`.
            'mode' => $validated['mode'] ?? MeetupEvent::MODE_IN_PERSON,
            'max_guests_per_member' => (int) ($validated['max_guests_per_member'] ?? 0),
            'category' => $validated['category'] ?? $group->category,
            'status' => $validated['status'] ?? MeetupEvent::STATUS_PUBLISHED,
            'city' => $validated['city'] ?? $group->city,
            'latitude' => $validated['latitude'] ?? $group->latitude,
            'longitude' => $validated['longitude'] ?? $group->longitude,
        ]);

        $this->counters->group($group);

        if ($event->status === MeetupEvent::STATUS_PUBLISHED) {
            $this->notifier->eventPublished($event);
            $this->facts->eventPublished($event, $user);
        }

        $this->audit->log('meetup.event.created', $user, $group, ['event' => $event->id]);

        return response()->json(['event' => $this->payload->event($event->load('group', 'organizer'), $user, full: true)], 201);
    }

    public function update(Request $request, MeetupEvent $event): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->manages($event, $user), 403, 'Only the organiser can change this event.');
        $validated = $request->validate($this->rules());
        $zone = $this->zoneOf($validated, $event);
        $this->assertTimes($validated, $event, $zone);

        $before = [
            'starts_at' => $event->starts_at?->toIso8601String(),
            'venue_name' => $event->venue_name,
            'online_url' => $event->online_url,
            'status' => $event->status,
        ];

        $changes = MeetupDefaults::withoutBlanks(collect($validated)->except(['cover', 'cover_image', 'group_id'])->all(), self::INHERITABLE);

        if (isset($changes['starts_at'])) {
            $changes['starts_at'] = $this->moment($changes['starts_at'], $zone);
        }

        if (array_key_exists('ends_at', $changes)) {
            $changes['ends_at'] = $this->moment($changes['ends_at'], $zone);
        }

        if ($request->hasFile('cover')) {
            $this->photos->delete($event->cover_image);
            $changes['cover_image'] = $this->photos->store($request->file('cover'), 'events');
        } elseif (array_key_exists('cover_image', $validated)) {
            $changes['cover_image'] = $validated['cover_image'];
        }

        $event->fill($changes)->save();
        $this->counters->group($event->group);

        $changed = [];

        foreach ($before as $key => $value) {
            $after = $key === 'starts_at' ? $event->starts_at?->toIso8601String() : $event->{$key};

            if ($value !== $after) {
                $changed[] = $key;
            }
        }

        if ($changed !== []) {
            $this->notifier->eventChanged($event, 'Updated: '.implode(', ', $changed).'.');
        }

        if ($event->wasChanged('status') && $event->status === MeetupEvent::STATUS_PUBLISHED) {
            $this->facts->eventPublished($event, $user);
        }

        $this->audit->log('meetup.event.updated', $user, $event->group, ['event' => $event->id, 'fields' => array_keys($changes)]);

        return response()->json(['event' => $this->payload->event($event->fresh()->load('group', 'organizer'), $user, full: true)]);
    }

    public function cancel(Request $request, MeetupEvent $event): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->manages($event, $user), 403, 'Only the organiser can cancel this event.');
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        $event->forceFill([
            'status' => MeetupEvent::STATUS_CANCELLED,
            'cancelled_at' => Carbon::now(),
            'cancellation_reason' => $validated['reason'] ?? null,
        ])->save();

        $this->counters->group($event->group);
        $this->notifier->eventCancelled($event, $validated['reason'] ?? null);
        $this->audit->log('meetup.event.cancelled', $user, $event->group, ['event' => $event->id]);

        return response()->json(['event' => $this->payload->event($event->fresh()->load('group', 'organizer'), $user, full: true)]);
    }

    /**
     * Deleting is for a mistake, cancelling is for a change of plans: the first leaves no
     * trace for the member who said they were coming, so the API keeps them apart.
     */
    public function destroy(Request $request, MeetupEvent $event): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->manages($event, $user), 403, 'Only the organiser can delete this event.');

        $group = $event->group;
        $event->delete();
        $this->counters->group($group);
        $this->audit->log('meetup.event.deleted', $user, $group, ['event' => $event->id]);

        return response()->json(['deleted' => true]);
    }

    /**
     * Going, interested, or not this time — and "going" on a full event becomes a seat on
     * the waitlist rather than a rejection, because the queue moves on its own.
     */
    public function respond(Request $request, MeetupEvent $event): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'status' => ['required', 'in:'.implode(',', MeetupEventResponse::STATUSES)],
            'guests' => ['nullable', 'integer', 'min:0', 'max:10'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        MeetupAccess::assertCanRead($event->group, $user);
        abort_unless($event->acceptResponses(), 409, 'This event is no longer taking answers.');

        $status = $validated['status'];
        $movedToWaitlist = false;

        if ($status === MeetupEventResponse::STATUS_GOING && $event->isFull()) {
            $status = MeetupEventResponse::STATUS_WAITLIST;
            $movedToWaitlist = true;
        }

        $response = $this->rsvps->respond($event, $user, $status, [
            'guests' => (int) ($validated['guests'] ?? 0),
            'note' => $validated['note'] ?? null,
        ]);

        $fresh = $event->fresh();

        if ($movedToWaitlist) {
            $this->notifier->eventChanged($fresh, 'A seat opened later — you are on the waitlist.');
        }

        $this->audit->log('meetup.event.respond', $user, $fresh->group, ['event' => $fresh->id, 'status' => $response->status]);

        return response()->json([
            'response' => [
                'status' => $response->status,
                'guests' => (int) $response->guests,
                'is_saved' => (bool) $response->is_saved,
                'waitlisted' => $movedToWaitlist,
            ],
            'event' => $this->payload->event($fresh->load('group', 'organizer'), $user),
        ]);
    }

    public function save(Request $request, MeetupEvent $event): JsonResponse
    {
        $user = $request->user();
        MeetupAccess::assertCanRead($event->group, $user);
        $validated = $request->validate(['saved' => ['nullable', 'boolean']]);
        // DELETE is the same handler as PUT, and it means the opposite by default: an
        // un-bookmark must not need a body a plain "remove" client would never send.
        $wanted = $request->isMethod('delete')
            ? false
            : filter_var($validated['saved'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $response = $this->rsvps->save($event, $user, $wanted);

        return response()->json([
            'saved' => (bool) $response->is_saved,
            'event' => $this->payload->event($event->fresh()->load('group', 'organizer'), $user),
        ]);
    }

    /**
     * The list a member scrolls to decide: who from the group is already coming.
     */
    public function attendees(Request $request, MeetupEvent $event): JsonResponse
    {
        $user = $request->user();
        $this->assertReadable($event, $user);
        $validated = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', MeetupEventResponse::STATUSES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return response()->json([
            'status' => $validated['status'] ?? MeetupEventResponse::STATUS_GOING,
            'people' => $this->attendeeRows(
                $event,
                $user,
                $validated['status'] ?? MeetupEventResponse::STATUS_GOING,
                (int) ($validated['limit'] ?? 100),
            ),
            'counts' => [
                'going' => (int) $event->attendees_count,
                'interested' => (int) $event->interested_count,
                'waitlist' => (int) $event->waitlist_count,
            ],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function attendeeRows(MeetupEvent $event, ?User $viewer, string $status, int $limit): array
    {
        $rows = MeetupEventResponse::query()
            ->with('user')
            ->where('event_id', $event->id)
            ->where('status', $status)
            ->orderBy('responded_at')
            ->limit(max($limit * 2, 20))
            ->get();

        $people = $rows->pluck('user')->filter()->values();
        $kept = $viewer === null ? $people : MeetupAccess::withoutBlocked($viewer, $people);

        return $rows
            ->filter(fn (MeetupEventResponse $row): bool => $kept->contains(fn (User $person): bool => $person->id === $row->user_id))
            ->take($limit)
            ->map(fn (MeetupEventResponse $row): array => [
                'user_id' => $row->user_id,
                'guests' => (int) $row->guests,
                'seat' => $row->seatCount(),
                'note' => $this->manages($event, $viewer) ? $row->note : null,
                'responded_at' => $row->responded_at?->toIso8601String(),
                'person' => $this->payload->person($row->user),
            ])
            ->values()
            ->all();
    }

    /**
     * A draft is a plan nobody has announced, so the people who could have written it are the
     * only ones allowed to open it — and they get a 404, not a 403, so the list of a group's
     * half-finished ideas does not leak through status codes either.
     */
    private function assertReadable(MeetupEvent $event, ?User $user): void
    {
        MeetupAccess::assertCanRead($event->group, $user);

        abort_if($event->status === MeetupEvent::STATUS_DRAFT && ! $this->manages($event, $user), 404);
    }

    private function manages(MeetupEvent $event, ?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $event->organizer_user_id === $user->id || MeetupAccess::manages($event->group, $user);
    }

    /**
     * Organisers always schedule; whether the rest of the group may is an operator's call,
     * because a running club and a ticketed concert want opposite answers.
     */
    private function maySchedule(MeetupGroup $group, User $user): bool
    {
        if (MeetupAccess::manages($group, $user)) {
            return true;
        }

        if (! filter_var((bool) config('atutu.meetup.members_may_schedule', true))) {
            return false;
        }

        $membership = MeetupAccess::membership($group, $user);

        return $membership !== null
            && $membership->status === MeetupGroupMember::STATUS_ACTIVE
            && $group->status === MeetupGroup::STATUS_ACTIVE;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function cover(Request $request, array $validated): ?string
    {
        if ($request->hasFile('cover')) {
            return $this->photos->store($request->file('cover'), 'events');
        }

        return $validated['cover_image'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating = false): array
    {
        $start = $creating ? 'required' : 'sometimes';

        return [
            'group_id' => [$creating ? 'required' : 'prohibited', 'integer'],
            'title' => [$start, 'string', 'max:200'],
            'title_myanmar' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'category' => ['nullable', MeetupCategories::rule()],
            'starts_at' => [$start, 'date'],
            'ends_at' => ['nullable', 'date'],
            'timezone' => ['nullable', 'timezone'],
            'mode' => ['nullable', 'in:'.implode(',', MeetupEvent::MODES)],
            'online_url' => ['nullable', 'url', 'max:500'],
            'venue_name' => ['nullable', 'string', 'max:200'],
            'venue_address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_guests_per_member' => ['nullable', 'integer', 'min:0', 'max:10'],
            'cover_image' => ['nullable', 'string', 'max:500'],
            'cover' => ['nullable', ...UploadRules::image((int) config('atutu.meetup.max_photo_kb', 8192))],
            'contact_note' => ['nullable', 'string', 'max:300'],
            'ticket_event_id' => ['nullable', 'integer', 'exists:booking_events,id'],
            'status' => ['nullable', 'in:'.implode(',', [MeetupEvent::STATUS_DRAFT, MeetupEvent::STATUS_PUBLISHED])],
        ];
    }

    /**
     * The schedule columns that hold a value rather than an absence.
     *
     * @var list<string>
     */
    private const INHERITABLE = ['timezone', 'mode', 'status', 'max_guests_per_member'];

    /**
     * The zone a schedule is written in. A `datetime-local` picker sends a wall clock with no
     * offset, and a gathering is booked for the clock of the place it happens in — reading
     * "Thu 17:30" as UTC would show the member standing in Yangon a Friday midnight.
     *
     * @param  array<string, mixed>  $validated
     */
    private function zoneOf(array $validated, ?MeetupEvent $event = null): string
    {
        return ($validated['timezone'] ?? null) ?: ($event?->timezone ?: MeetupGroup::FALLBACK_TIMEZONE);
    }

    /**
     * An input that already carries an offset keeps it; a bare one is read in the event's zone
     * and then normalised, because Eloquent writes a Carbon's own wall clock into a column the
     * app reads back as UTC.
     */
    private function moment(?string $value, string $zone): ?Carbon
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $moment = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', $value) === 1
            ? Carbon::parse($value)
            : Carbon::parse($value, $zone);

        return $moment->setTimezone(config('app.timezone'));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertTimes(array $validated, ?MeetupEvent $event = null, string $zone = 'UTC'): void
    {
        if (! isset($validated['starts_at'])) {
            return;
        }

        $starts = $this->moment($validated['starts_at'], $zone);
        $ends = $this->moment($validated['ends_at'] ?? null, $zone);

        abort_if($ends !== null && $ends->lessThanOrEqualTo($starts), 422, 'The event must end after it starts.');

        if ($event === null) {
            abort_if($starts->lt(now()->subHours(config('atutu.meetup.schedule_backfill_hours', 24))), 422, 'Pick a start time in the future.');
        }
    }
}
