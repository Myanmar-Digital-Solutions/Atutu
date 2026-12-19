<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The seat maths: who is in, who waits, and who gets promoted when a seat opens.
 *
 * Three counters live on the event row so a list of twenty gatherings is twenty
 * indexed reads rather than twenty aggregates. They are recomputed from the response
 * rows inside the same transaction that changed one, which is the only way the
 * going list and the capacity chip can be trusted to agree.
 */
final class MeetupRsvps
{
    /**
     * @param  array{guests?: int, note?: string|null}  $extra
     */
    public function respond(MeetupEvent $event, User $user, string $status, array $extra = []): MeetupEventResponse
    {
        return DB::transaction(function () use ($event, $user, $status, $extra): MeetupEventResponse {
            $locked = MeetupEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $response = MeetupEventResponse::query()->firstOrNew([
                'event_id' => $locked->id,
                'user_id' => $user->id,
            ]);

            $wasGoing = $response->exists && $response->occupiesSeat();
            $guests = $this->guestsFor($locked, $user, (int) ($extra['guests'] ?? 0), $status);

            $response->fill([
                'status' => $status,
                'guests' => $status === MeetupEventResponse::STATUS_GOING ? $guests : 0,
                'note' => $extra['note'] ?? $response->note,
                'responded_at' => Carbon::now(),
            ])->save();

            $this->recount($locked);

            // A seat freed by someone dropping out goes to whoever asked for it first,
            // so a full yoga class empties its own waitlist without an organiser.
            if ($wasGoing && $status !== MeetupEventResponse::STATUS_GOING) {
                $this->promoteOne($locked->fresh());
            }

            return $response;
        });
    }

    /**
     * The bookmark is deliberately not a response: saving an event a friend mentioned
     * must not tell the organiser that someone is coming.
     */
    public function save(MeetupEvent $event, User $user, bool $saved = true): MeetupEventResponse
    {
        $response = MeetupEventResponse::query()->firstOrNew([
            'event_id' => $event->id,
            'user_id' => $user->id,
        ]);

        $response->fill(['is_saved' => $saved])->save();

        return $response;
    }

    public function recount(MeetupEvent $event): MeetupEvent
    {
        $rows = MeetupEventResponse::query()
            ->where('event_id', $event->id)
            ->get(['status', 'guests']);

        $event->forceFill([
            'attendees_count' => (int) $rows
                ->filter(fn ($row) => $row->status === MeetupEventResponse::STATUS_GOING)
                ->sum(fn ($row) => 1 + max(0, (int) $row->guests)),
            'interested_count' => $rows->where('status', MeetupEventResponse::STATUS_INTERESTED)->count(),
            'waitlist_count' => $rows->where('status', MeetupEventResponse::STATUS_WAITLIST)->count(),
        ])->save();

        return $event;
    }

    /**
     * Guests are capped by the organiser's per-member allowance and by the room, so a
     * member cannot book four mats for a party of one.
     */
    private function guestsFor(MeetupEvent $event, User $user, int $asked, string $status): int
    {
        $guests = min(max(0, $asked), max(0, (int) $event->max_guests_per_member));

        if ($status !== MeetupEventResponse::STATUS_GOING || $event->capacity === null) {
            return $guests;
        }

        $taken = MeetupEventResponse::query()
            ->where('event_id', $event->id)
            ->where('user_id', '!=', $user->id)
            ->where('status', MeetupEventResponse::STATUS_GOING)
            ->get(['guests'])
            ->sum(fn ($row) => 1 + max(0, (int) $row->guests));

        return (int) max(0, min($guests, $event->capacity - 1 - $taken));
    }

    private function promoteOne(MeetupEvent $event): ?MeetupEventResponse
    {
        $promoted = null;

        foreach ($this->waiting($event) as $response) {
            $fresh = $event->fresh();

            // Only a seat that is genuinely empty is handed out. An uncapped event never
            // reports itself full, so it still moves one place at a time: somebody who chose
            // the waitlist rather than saying "going" is not owed a spot by an unrelated exit.
            if ($fresh === null || $fresh->isFull() || ($promoted !== null && $fresh->capacity === null)) {
                break;
            }

            $guests = $this->guestsFor($fresh, $response->user ?? User::query()->find($response->user_id), 0, MeetupEventResponse::STATUS_GOING);

            $response->fill([
                'status' => MeetupEventResponse::STATUS_GOING,
                'guests' => $guests,
                'responded_at' => Carbon::now(),
            ])->save();

            $this->recount($fresh);
            $promoted = $response;
        }

        return $promoted;
    }

    /**
     * @return Collection<int, MeetupEventResponse>
     */
    private function waiting(MeetupEvent $event): Collection
    {
        return MeetupEventResponse::query()
            ->where('event_id', $event->id)
            ->where('status', MeetupEventResponse::STATUS_WAITLIST)
            ->orderBy('responded_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }
}
