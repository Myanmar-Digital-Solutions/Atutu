<?php

namespace App\Modules\Desk\Services;

use App\Modules\Desk\Models\SlaPolicy;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Keeping the promises a shop made to its customers.
 *
 * Three verbs, because there are three moments. `start` stamps a ticket with the
 * deadlines its policy asks for; `sync` stops and restarts the clock when a ticket
 * waits on the customer, because a promise should not rot while nobody at the desk
 * can act; `evaluate` decides what really happened — was the reply late, was the
 * fix late — and hands a live breach to whoever the policy named.
 *
 * Nothing here trusts a stored deadline as a verdict. A breach is written once,
 * from the ticket's own timestamps, so a report never has to rebuild history and a
 * ticket answered late still says so after it is closed.
 *
 * The clock starts when the customer wrote in, not when the urgency was restated:
 * raising a three-day-old ticket to urgent should bring a supervisor in, not buy
 * four more hours.
 */
class SlaService
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * Write or rewrite a policy, then re-promise the live tickets it covers.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?SlaPolicy $policy = null): SlaPolicy
    {
        $fields = $this->fields($workspace, $attributes, $policy);

        $row = $policy === null ? SlaPolicy::query()->create($fields) : $policy->fill($fields);
        $row->save();

        $this->restamp($workspace);

        return $row->fresh();
    }

    /**
     * Stop measuring by this policy.
     *
     * The tickets it stamped keep the deadlines they were given — a promise
     * already broken is not unbroken by deleting the rule — but they stop being
     * escalated by it, and live ones are offered whatever the remaining policies
     * still promise.
     */
    public function remove(SlaPolicy $policy): void
    {
        $workspace = $policy->workspace;

        Ticket::query()
            ->where('workspace_id', $policy->workspace_id)
            ->where('sla_policy_id', $policy->id)
            ->update(['sla_policy_id' => null]);

        $policy->delete();

        if ($workspace !== null) {
            $this->restamp($workspace);
        }
    }

    /**
     * The policy that speaks for this ticket: the lowest position whose criteria
     * fit, or none when the shop has written nothing that covers it.
     */
    public function pick(SuiteWorkspace $workspace, Ticket $ticket): ?SlaPolicy
    {
        $policies = SlaPolicy::query()
            ->where('workspace_id', $workspace->id)
            ->active()
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        foreach ($policies as $policy) {
            if ($policy->hasTarget() && $policy->matches($ticket)) {
                return $policy;
            }
        }

        return null;
    }

    /**
     * Stamp a ticket with the deadlines its policy asks for.
     *
     * Called when a ticket is born, whenever its urgency or channel moves it under
     * another policy, and after a policy is written. Breach flags are left alone:
     * they record what happened under the promise that was in force then.
     */
    public function start(SuiteWorkspace $workspace, Ticket $ticket, ?Carbon $from = null): Ticket
    {
        $policy = $this->pick($workspace, $ticket);
        $from ??= $ticket->created_at ?? now();

        if ($policy === null) {
            // Nothing measures this ticket any more. What it was already promised
            // stays on the record — a deadline the desk wrote is not unwritten by
            // retiring the rule that produced it — but the clock is let go, and so
            // is the policy a live breach would be chased under.
            $ticket->forceFill([
                'sla_policy_id' => null,
                'sla_paused_at' => null,
            ])->save();

            return $ticket->fresh();
        }

        $fields = [
            'sla_policy_id' => $policy->id,
            'first_response_due_at' => $policy->first_response_mins === null
                ? null
                : $this->deadline($from, (int) $policy->first_response_mins, $policy, $workspace),
            'resolution_due_at' => $policy->resolution_mins === null
                ? null
                : $this->deadline($from, (int) $policy->resolution_mins, $policy, $workspace),
        ];

        // The queue sorts and the dashboard counts by `due_at`, so the headline
        // deadline is the promise the policy measured, not the guess the urgency
        // was worth when the ticket was born.
        if ($fields['resolution_due_at'] !== null) {
            $fields['due_at'] = $fields['resolution_due_at'];
        }

        $ticket->forceFill($fields)->save();

        return $ticket->fresh();
    }

    /**
     * Move the clock on or off with the ticket's status.
     */
    public function sync(SuiteWorkspace $workspace, Ticket $ticket, ?Carbon $now = null): Ticket
    {
        $now ??= now();

        $policy = $ticket->sla_policy_id === null
            ? null
            : SlaPolicy::query()->whereKey($ticket->sla_policy_id)->first();

        if ($policy === null) {
            if ($ticket->sla_paused_at === null) {
                return $ticket;
            }

            $ticket->forceFill(['sla_paused_at' => null])->save();

            return $ticket->fresh();
        }

        $paused = $ticket->sla_paused_at === null
            ? null
            : Carbon::parse((string) $ticket->sla_paused_at);

        if ($policy->pausesOn($ticket)) {
            if ($paused !== null) {
                return $ticket;
            }

            $ticket->forceFill(['sla_paused_at' => $now])->save();

            return $ticket->fresh();
        }

        if ($paused === null) {
            return $ticket;
        }

        // The time spent waiting on the customer is given back to the team, to
        // whichever deadlines are still running.
        $minutes = intdiv(max(0, $now->getTimestamp() - $paused->getTimestamp()), 60);

        $ticket->forceFill([
            'sla_paused_at' => null,
            'first_response_due_at' => $ticket->first_response_due_at === null
                ? null
                : $ticket->first_response_due_at->copy()->addMinutes($minutes),
            'resolution_due_at' => $ticket->resolution_due_at === null
                ? null
                : $ticket->resolution_due_at->copy()->addMinutes($minutes),
        ])->save();

        return $ticket->fresh();
    }

    /**
     * Say what happened, and escalate a live breach the way the policy asked.
     */
    public function evaluate(SuiteWorkspace $workspace, Ticket $ticket, ?Carbon $now = null): Ticket
    {
        $now ??= now();
        $ticket = $this->sync($workspace, $ticket, $now);

        // A ticket set aside is not a ticket being late, and only a ticket the team
        // can still act on is worth waking somebody for.
        $live = in_array($ticket->status, Ticket::OPEN_STATUSES, true)
            && $ticket->sla_paused_at === null;

        $escalate = false;

        if ($ticket->first_response_due_at !== null && $ticket->first_response_breached_at === null) {
            $when = $this->verdict($ticket, ['first_response_at', 'resolved_at', 'closed_at'], $now);

            if ($when !== null && $when->greaterThan($ticket->first_response_due_at)) {
                $ticket->forceFill(['first_response_breached_at' => $when])->save();
                $escalate = $live && $ticket->first_response_at === null;
            }
        }

        if ($ticket->resolution_due_at !== null && $ticket->resolution_breached_at === null) {
            $when = $this->verdict($ticket, ['resolved_at', 'closed_at'], $now);

            if ($when !== null && $when->greaterThan($ticket->resolution_due_at)) {
                $ticket->forceFill(['resolution_breached_at' => $when])->save();
                $escalate = $escalate || ($live && $ticket->resolved_at === null);
            }
        }

        return $escalate ? $this->escalate($workspace, $ticket, $now) : $ticket;
    }

    /**
     * Walk the tickets whose promise has run out and settle them.
     *
     * Cheap by construction: only rows past a deadline they have not been marked
     * for, or holding a clock that may have to start or stop again, are loaded.
     *
     * @return array{checked: int, breached: int}
     */
    public function sweep(SuiteWorkspace $workspace, ?Carbon $now = null): array
    {
        $now ??= now();

        $rows = Ticket::query()
            ->where('workspace_id', $workspace->id)
            ->where(function ($query) use ($now): void {
                $query
                    ->where(function ($q) use ($now): void {
                        $q->whereNull('first_response_breached_at')
                            ->whereNotNull('first_response_due_at')
                            ->where('first_response_due_at', '<', $now);
                    })
                    ->orWhere(function ($q) use ($now): void {
                        $q->whereNull('resolution_breached_at')
                            ->whereNotNull('resolution_due_at')
                            ->where('resolution_due_at', '<', $now);
                    })
                    ->orWhereNotNull('sla_paused_at');
            })
            ->get();

        $breached = 0;

        foreach ($rows as $ticket) {
            $before = [(string) $ticket->first_response_breached_at, (string) $ticket->resolution_breached_at];
            $after = $this->evaluate($workspace, $ticket, $now);

            if ($before !== [(string) $after->first_response_breached_at, (string) $after->resolution_breached_at]) {
                $breached++;
            }
        }

        return ['checked' => $rows->count(), 'breached' => $breached];
    }

    /**
     * The deadline for a promise of `$minutes`, counted over the hours the shop is
     * actually open when its policy says so.
     *
     * The instant comes back in the timezone it was asked in, because every other
     * reader of these columns works in the application's own.
     */
    public function deadline(Carbon $from, int $minutes, SlaPolicy $policy, SuiteWorkspace $workspace): Carbon
    {
        $from = $from->copy();
        $remaining = max(0, $minutes);

        if (! $policy->tracksBusinessHours()) {
            return $from->addMinutes($remaining);
        }

        $origin = $from->getTimezone();
        $cursor = $from->copy()->setTimezone($this->timezone($workspace));
        $weekly = $this->weeklyCapacity($policy);

        for ($steps = 0; $steps < 400 && $remaining > 0; $steps++) {
            // A promise longer than a week is spent a week at a time, so the walk
            // below never has to count out years of Tuesdays.
            if ($weekly > 0 && $remaining >= $weekly) {
                $weeks = intdiv($remaining, $weekly);
                $cursor = $cursor->addWeeks($weeks);
                $remaining -= $weeks * $weekly;

                continue;
            }

            $window = $this->window($cursor, $policy);

            if ($window === null) {
                $cursor = $this->nextOpening($cursor, $policy);

                continue;
            }

            [$opens, $closes] = $window;
            $available = intdiv(max(0, $closes->getTimestamp() - $opens->getTimestamp()), 60);

            if ($available >= $remaining) {
                return $opens->copy()->addMinutes($remaining)->setTimezone($origin);
            }

            $remaining -= $available;
            $cursor = $closes->copy();
        }

        return $cursor->setTimezone($origin);
    }

    /**
     * Re-promise the live tickets of a workspace after its policies moved.
     */
    private function restamp(SuiteWorkspace $workspace): void
    {
        foreach (Ticket::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', Ticket::OPEN_STATUSES)
            ->get() as $ticket) {
            $this->start($workspace, $ticket);
        }
    }

    /**
     * Hand a live breach to the person the policy named.
     */
    private function escalate(SuiteWorkspace $workspace, Ticket $ticket, Carbon $now): Ticket
    {
        $policy = $ticket->sla_policy_id === null
            ? null
            : SlaPolicy::query()->whereKey($ticket->sla_policy_id)->first();

        if ($policy === null) {
            return $ticket;
        }

        $to = $policy->escalate_to_member_id === null
            ? null
            : SuiteMember::query()
                ->where('workspace_id', $workspace->id)
                ->whereKey($policy->escalate_to_member_id)
                ->first();

        // A policy that only measures does not rewrite the ticket it measured; one
        // that names a target moves it somewhere the queue cannot ignore.
        $fields = $to === null && $policy->escalate_priority === null
            ? []
            : ['status' => Ticket::STATUS_ESCALATED];

        if ($policy->escalate_priority !== null
            && $this->rank($policy->escalate_priority) > $this->rank((string) $ticket->priority)) {
            $fields['priority'] = $policy->escalate_priority;
        }

        if ($to !== null) {
            $fields['assignee_member_id'] = (int) $to->id;
        }

        if ($fields !== []) {
            // Deliberately not TicketService::save: restating a priority through the
            // door that retimes a clock would move the deadline that just broke.
            $ticket->forceFill($fields)->save();
        }

        $recipient = $to?->user ?? $ticket->assignee?->user;

        if ($recipient !== null) {
            $this->notifications->notify(
                $recipient,
                'suite.sla',
                sprintf('%s broke its promise', $ticket->number),
                sprintf(
                    '"%s" passed the %s deadline of %s at %s.',
                    mb_substr((string) $ticket->subject, 0, 80),
                    $this->which($ticket),
                    $policy->name,
                    $now->copy()->setTimezone($this->timezone($workspace))->toDateTimeString(),
                ),
                [
                    'ticket_id' => (int) $ticket->id,
                    'workspace_id' => (int) $workspace->id,
                    'policy_id' => (int) $policy->id,
                ],
            );
        }

        return $ticket->fresh();
    }

    private function which(Ticket $ticket): string
    {
        return match (true) {
            $ticket->first_response_breached_at !== null && $ticket->resolution_breached_at !== null => 'first-reply and resolution',
            $ticket->resolution_breached_at !== null => 'resolution',
            default => 'first-reply',
        };
    }

    /**
     * When a deadline should be judged, or null while it is still only running.
     *
     * A ticket that has been answered, resolved or closed is judged at the moment
     * that happened; one the team still holds is judged now; one waiting on the
     * customer has stopped counting and is judged when it comes back.
     *
     * @param  list<string>  $columns
     */
    private function verdict(Ticket $ticket, array $columns, Carbon $now): ?Carbon
    {
        foreach ($columns as $column) {
            $value = $ticket->getAttribute($column);

            if ($value instanceof Carbon) {
                return $value;
            }
        }

        return $ticket->sla_paused_at === null ? $now : null;
    }

    /**
     * The working window still open at this instant, or null when the desk is shut.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function window(Carbon $cursor, SlaPolicy $policy): ?array
    {
        if (! $policy->worksOn((int) $cursor->format('N'))) {
            return null;
        }

        $opens = $cursor->copy()->setTimeFromTimeString((string) $policy->work_start);
        $closes = $cursor->copy()->setTimeFromTimeString((string) $policy->work_end);

        if ($cursor->lessThan($opens)) {
            return [$opens, $closes];
        }

        return $cursor->lessThan($closes) ? [$cursor->copy(), $closes] : null;
    }

    private function nextOpening(Carbon $cursor, SlaPolicy $policy): Carbon
    {
        $day = $cursor->copy()->addDay()->startOfDay();

        for ($tries = 0; $tries < 8; $tries++) {
            if ($policy->worksOn((int) $day->format('N'))) {
                return $day->setTimeFromTimeString((string) $policy->work_start);
            }

            $day = $day->addDay();
        }

        // Only reachable when no working day was left in the week, which the
        // writer of a policy is not allowed to do.
        return $cursor->copy()->addWeek();
    }

    /**
     * Working minutes in a week.
     */
    private function weeklyCapacity(SlaPolicy $policy): int
    {
        $day = Carbon::now('UTC')->startOfWeek();
        $total = 0;

        for ($i = 0; $i < 7; $i++) {
            if ($policy->worksOn((int) $day->format('N'))) {
                $opens = $day->copy()->setTimeFromTimeString((string) $policy->work_start);
                $closes = $day->copy()->setTimeFromTimeString((string) $policy->work_end);
                $total += max(0, intdiv($closes->getTimestamp() - $opens->getTimestamp(), 60));
            }

            $day = $day->addDay();
        }

        return $total;
    }

    private function timezone(SuiteWorkspace $workspace): DateTimeZone
    {
        $given = trim((string) $workspace->timezone);

        try {
            return new DateTimeZone($given === '' ? 'UTC' : $given);
        } catch (\Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    /**
     * Urgencies are ranked by the order the desk lists them: low first, urgent last.
     */
    private function rank(string $priority): int
    {
        $rank = array_search($priority, Ticket::PRIORITIES, true);

        return $rank === false ? 0 : (int) $rank;
    }

    /**
     * Whether the caller spoke about this field at all. Silence keeps the answer
     * already on file; an explicit null erases it — and `??` cannot tell the two
     * apart, which would leave a half-written policy impossible to correct.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function taken(array $attributes, string $key, mixed $fallback): mixed
    {
        return array_key_exists($key, $attributes) ? $attributes[$key] : $fallback;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function fields(SuiteWorkspace $workspace, array $attributes, ?SlaPolicy $policy): array
    {
        $name = trim((string) $this->taken($attributes, 'name', $policy?->name ?? ''));

        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => ['A policy needs a name of up to 120 characters.']]);
        }

        $status = (string) $this->taken($attributes, 'status', $policy?->status ?? SlaPolicy::STATUS_ACTIVE);

        if (! in_array($status, SlaPolicy::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => ['A policy is active or paused.']]);
        }

        $pause = $this->taken($attributes, 'pause_statuses', $policy?->pause_statuses);
        $escalate = trim((string) $this->taken($attributes, 'escalate_priority', $policy?->escalate_priority ?? ''));

        if ($escalate !== '' && ! in_array($escalate, Ticket::PRIORITIES, true)) {
            throw ValidationException::withMessages([
                'escalate_priority' => ['A broken promise cannot be escalated to an urgency that does not exist.'],
            ]);
        }

        $fields = [
            'workspace_id' => (int) $workspace->id,
            'name' => $name,
            'status' => $status,
            'position' => (int) (
                $this->taken($attributes, 'position', null)
                ?? $policy?->position
                ?? $this->nextPosition($workspace)
            ),
            'priorities' => $this->within(
                $this->taken($attributes, 'priorities', $policy?->priorities()),
                Ticket::PRIORITIES,
                'priorities',
                'An urgency in that list is not one this desk knows.',
            ),
            'channels' => $this->within(
                $this->taken($attributes, 'channels', $policy?->channels()),
                Ticket::CHANNELS,
                'channels',
                'A channel in that list is not one this desk reads.',
            ),
            'first_response_mins' => $this->minutes(
                $this->taken($attributes, 'first_response_mins', $policy?->first_response_mins),
                'first_response_mins',
            ),
            'resolution_mins' => $this->minutes(
                $this->taken($attributes, 'resolution_mins', $policy?->resolution_mins),
                'resolution_mins',
            ),
            'work_week' => $this->week($this->taken($attributes, 'work_week', $policy?->workDays())),
            'work_start' => $this->clock($this->taken($attributes, 'work_start', $policy?->work_start), 'work_start'),
            'work_end' => $this->clock($this->taken($attributes, 'work_end', $policy?->work_end), 'work_end'),
            'pause_statuses' => $pause === null
                ? [Ticket::STATUS_ON_HOLD]
                : $this->within($pause, Ticket::OPEN_STATUSES, 'pause_statuses', 'Only a working status can stop the clock.'),
            'escalate_priority' => $escalate === '' ? null : $escalate,
            'escalate_to_member_id' => $this->member(
                $workspace,
                $this->taken($attributes, 'escalate_to_member_id', $policy?->escalate_to_member_id),
            ),
        ];

        // Working days, an opening hour and a closing hour are one decision, not
        // three: half a calendar cannot be measured against.
        $written = ($fields['work_week'] === [] ? 0 : 1)
            + ($fields['work_start'] === null ? 0 : 1)
            + ($fields['work_end'] === null ? 0 : 1);

        if ($written !== 0 && $written !== 3) {
            throw ValidationException::withMessages([
                'work_week' => ['Working days, an opening hour and a closing hour go together.'],
            ]);
        }

        if ($fields['work_start'] !== null
            && $fields['work_end'] !== null
            && $fields['work_start'] >= $fields['work_end']) {
            throw ValidationException::withMessages(['work_end' => ['The desk has to close after it opens.']]);
        }

        if ($fields['first_response_mins'] === null && $fields['resolution_mins'] === null) {
            throw ValidationException::withMessages([
                'first_response_mins' => ['A policy has to promise a first reply, a resolution, or both.'],
            ]);
        }

        if ($fields['first_response_mins'] !== null
            && $fields['resolution_mins'] !== null
            && $fields['first_response_mins'] > $fields['resolution_mins']) {
            throw ValidationException::withMessages([
                'first_response_mins' => ['The first reply cannot be given more time than the whole fix.'],
            ]);
        }

        // An escalation that raises the urgency has to outrank at least one of the
        // urgencies the policy covers, or it promises a move and delivers none.
        if ($fields['escalate_priority'] !== null && $fields['priorities'] !== []) {
            $floor = min(array_map(fn (string $priority): int => $this->rank($priority), $fields['priorities']));

            if ($this->rank((string) $fields['escalate_priority']) <= $floor) {
                throw ValidationException::withMessages([
                    'escalate_priority' => ['Escalating a ticket already written at that urgency changes nothing.'],
                ]);
            }
        }

        return $fields;
    }

    /**
     * A list the caller wrote, checked against the words this desk knows. An empty
     * list means "any", which is what makes a catch-all policy possible.
     *
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function within(mixed $value, array $allowed, string $field, string $message): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        $clean = array_values(array_unique(array_map(
            static fn (mixed $item): string => trim((string) $item),
            is_array($value) ? $value : [$value],
        )));

        foreach ($clean as $item) {
            if ($item !== '' && ! in_array($item, $allowed, true)) {
                throw ValidationException::withMessages([$field => [$message]]);
            }
        }

        return array_values(array_filter($clean, static fn (string $item): bool => $item !== ''));
    }

    private function minutes(mixed $value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $minutes = (int) $value;

        if ($minutes < SlaPolicy::MIN_TARGET || $minutes > SlaPolicy::MAX_TARGET) {
            throw ValidationException::withMessages([
                $field => [sprintf('A promise runs from %d minutes to %d.', SlaPolicy::MIN_TARGET, SlaPolicy::MAX_TARGET)],
            ]);
        }

        return $minutes;
    }

    /**
     * @return list<int>
     */
    private function week(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        $days = [];

        foreach (is_array($value) ? $value : [$value] as $day) {
            $number = (int) $day;

            if ($number < 1 || $number > 7) {
                throw ValidationException::withMessages([
                    'work_week' => ['Working days are counted from Monday (1) to Sunday (7).'],
                ]);
            }

            $days[$number] = true;
        }

        $days = array_keys($days);
        sort($days);

        return $days;
    }

    private function clock(mixed $value, string $field): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            throw ValidationException::withMessages([$field => ['Write the hour as HH:MM, 24-hour.']]);
        }

        return $value;
    }

    private function member(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $member = SuiteMember::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($member === null) {
            throw ValidationException::withMessages([
                'escalate_to_member_id' => ['That person does not hold a seat here.'],
            ]);
        }

        return (int) $member->id;
    }

    private function nextPosition(SuiteWorkspace $workspace): int
    {
        return (int) SlaPolicy::query()->where('workspace_id', $workspace->id)->max('position') + 10;
    }
}
