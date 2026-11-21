<?php

namespace App\Modules\Desk\Services;

use App\Modules\Accounting\Models\Party;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Services\SequenceService;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The life of a promise: a customer reports a problem, somebody owns it, and it
 * ends in a fix the customer accepted.
 *
 * The deadline comes from the workspace's own service-level policy when one covers
 * the ticket, and from the hours that go with the urgency the agent wrote when none
 * does. The requester is always a Books contact, because the team serving somebody
 * must know who they serve.
 */
class TicketService
{
    private const NUMBER_PREFIX = 'TKT-';

    public function __construct(
        private readonly SequenceService $sequences,
        private readonly AutomationService $automations,
        private readonly CustomFieldService $customFields,
        private readonly SlaService $sla,
    ) {}

    public function save(SuiteWorkspace $workspace, array $attributes, ?Ticket $ticket = null, ?SuiteMember $actor = null): Ticket
    {
        $subject = trim((string) ($attributes['subject'] ?? $ticket?->subject ?? ''));

        if (mb_strlen($subject) < 3 || mb_strlen($subject) > 200) {
            throw ValidationException::withMessages(['subject' => ['A ticket needs a subject of 3 to 200 characters.']]);
        }

        $priority = (string) ($attributes['priority'] ?? $ticket?->priority ?? Ticket::PRIORITY_MEDIUM);

        if (! in_array($priority, Ticket::PRIORITIES, true)) {
            throw ValidationException::withMessages(['priority' => ['A ticket is low, medium, high or urgent.']]);
        }

        $channel = (string) ($attributes['channel'] ?? $ticket?->channel ?? Ticket::CHANNEL_WEB);

        if (! in_array($channel, Ticket::CHANNELS, true)) {
            throw ValidationException::withMessages(['channel' => ['Say where the ticket came from.']]);
        }

        $partyId = $this->party($workspace, $attributes['party_id'] ?? $ticket?->party_id);

        $fields = [
            'subject' => $subject,
            'description' => $this->text($attributes['description'] ?? $ticket?->description, 5000),
            'priority' => $priority,
            'channel' => $channel,
            'party_id' => $partyId,
        ];

        if ($ticket === null) {
            $fields['workspace_id'] = $workspace->id;
            $fields['number'] = $this->nextNumber($workspace);
            $fields['status'] = Ticket::STATUS_OPEN;
            $fields['assignee_member_id'] = $this->member($workspace, $attributes['assignee_member_id'] ?? null);
            $fields['created_by'] = $actor?->id;
            $fields['due_at'] = $this->dueAt($attributes['due_at'] ?? null, $priority);

            $created = Ticket::query()->create($fields)->fresh();

            // The promise is stamped before anything is told about the ticket, so a
            // rule that reads it finds a deadline on it.
            $created = $this->sla->start($workspace, $created);

            $this->automations->record($workspace, SuiteSubjects::TICKET, (int) $created->id, true, $actor);

            return $created;
        }

        if ($ticket->isClosed()) {
            throw ValidationException::withMessages(['ticket' => ['That ticket is closed. Reopen it first.']]);
        }

        // A restated urgency is a restated promise: the clock restarts from now
        // unless the agent named the deadline themselves.
        if ($priority !== $ticket->priority) {
            $fields['due_at'] = $this->dueAt($attributes['due_at'] ?? null, $priority);
        }

        if (array_key_exists('assignee_member_id', $attributes)) {
            $fields['assignee_member_id'] = $this->member($workspace, $attributes['assignee_member_id']);
        }

        $this->customFields->assertAnswered($workspace, SuiteSubjects::TICKET, (int) $ticket->id);

        $wasUrgency = (string) $ticket->priority;
        $wasChannel = (string) $ticket->channel;

        // A required field left blank is a hole in the record: the ticket may be
        // read, but it may not be changed until the answer is given.
        $ticket->fill($fields)->save();
        $ticket = $ticket->fresh();

        // New urgency or a new channel can put the ticket under another policy, so
        // it is re-promised — from the hour the customer wrote, not from now.
        if ($priority !== $wasUrgency || $channel !== $wasChannel) {
            $ticket = $this->sla->start($workspace, $ticket);
        }

        $this->automations->record($workspace, SuiteSubjects::TICKET, (int) $ticket->id, false, $actor);

        return $ticket;
    }

    /**
     * Give the ticket an owner. A claimed ticket is being worked, even if the
     * agent has not said a word yet.
     */
    public function assign(SuiteWorkspace $workspace, Ticket $ticket, mixed $memberId): Ticket
    {
        if ($ticket->isClosed()) {
            throw ValidationException::withMessages(['ticket' => ['That ticket is closed. Reopen it first.']]);
        }

        $ticket->forceFill([
            'assignee_member_id' => $this->member($workspace, $memberId),
            'status' => $ticket->status === Ticket::STATUS_OPEN && $memberId !== null
                ? Ticket::STATUS_IN_PROGRESS
                : $ticket->status,
        ])->save();

        // A ticket claimed out of the waiting-on-customer pile starts its clock
        // again, so the hours the customer took do not count against the agent.
        return $this->sla->sync($workspace, $ticket->fresh())->load('assignee.user');
    }

    /**
     * Move a ticket within the working statuses.
     *
     * Setting one aside is the move the clock cares about: a ticket waiting on the
     * customer cannot also be a ticket the team is late on, so the hours spent
     * waiting are given back when it comes off the shelf. Finishing a ticket is not
     * done here — resolving one owes the customer an explanation, and closing one
     * owes their agreement.
     */
    public function status(SuiteWorkspace $workspace, Ticket $ticket, string $status, ?SuiteMember $actor = null): Ticket
    {
        if (! in_array($status, [Ticket::STATUS_IN_PROGRESS, Ticket::STATUS_ON_HOLD, Ticket::STATUS_ESCALATED], true)) {
            throw ValidationException::withMessages([
                'status' => ['Write in progress, on hold or escalated — resolving and closing have their own doors.'],
            ]);
        }

        if (! in_array($ticket->status, Ticket::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages(['ticket' => ['That ticket is already '.$ticket->status.'. Reopen it first.']]);
        }

        $ticket->forceFill(['status' => $status])->save();
        $ticket = $this->sla->evaluate($workspace, $ticket->fresh());
        $this->automations->record($workspace, SuiteSubjects::TICKET, (int) $ticket->id, false, $actor);

        return $ticket->load('assignee.user', 'party');
    }

    /**
     * The fix went out. What was done is written down, because "fixed" without
     * a how is a story nobody can repeat.
     */
    public function resolve(SuiteWorkspace $workspace, Ticket $ticket, ?string $resolution = null): Ticket
    {
        if (! in_array($ticket->status, Ticket::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages(['ticket' => ['That ticket is already '.$ticket->status.'.']]);
        }

        $resolution = trim((string) $resolution);

        if ($resolution === '') {
            throw ValidationException::withMessages(['resolution' => ['Say what fixed it before resolving the ticket.']]);
        }

        $ticket->forceFill([
            'status' => Ticket::STATUS_RESOLVED,
            'resolution' => mb_substr($resolution, 0, 5000),
            'resolved_at' => now(),
        ])->save();

        // Settled at once, so the answer that comes back from this call already
        // says whether the promise was kept.
        return $this->sla->evaluate($workspace, $ticket->fresh())->load('assignee.user', 'party');
    }

    /**
     * The customer accepted it. A resolved ticket closes; an open one does not,
     * because closing a ticket is not the same as finishing it.
     */
    public function close(SuiteWorkspace $workspace, Ticket $ticket): Ticket
    {
        if ($ticket->status !== Ticket::STATUS_RESOLVED) {
            throw ValidationException::withMessages(['ticket' => ['Resolve the ticket before closing it.']]);
        }

        $ticket->forceFill([
            'status' => Ticket::STATUS_CLOSED,
            'closed_at' => now(),
        ])->save();

        return $this->sla->evaluate($workspace, $ticket->fresh())->load('assignee.user', 'party');
    }

    /**
     * It came back. The fix did not hold, so the ticket is worked again and the
     * resolution record is dropped: the next one must be written fresh.
     *
     * A reopened ticket is a new promise — the clock starts again from now — but
     * the breaches it already collected stay on the record, because they happened.
     */
    public function reopen(SuiteWorkspace $workspace, Ticket $ticket): Ticket
    {
        if (in_array($ticket->status, Ticket::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages(['ticket' => ['That ticket is still open.']]);
        }

        $ticket->forceFill([
            'status' => Ticket::STATUS_IN_PROGRESS,
            'resolved_at' => null,
            'closed_at' => null,
            'resolution' => null,
        ])->save();

        $ticket = $this->sla->start($workspace, $ticket->fresh(), now());

        return $ticket->load('assignee.user', 'party');
    }

    /**
     * The customer's verdict on the answer.
     *
     * Only a settled ticket may be judged: while the work is live the question has
     * no answer yet, and a rating taken before the fix measures patience rather than
     * service. A customer who changes their mind overwrites their first answer, so
     * one ticket is one opinion in the tally however often they tap.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function rate(Ticket $ticket, array $attributes): Ticket
    {
        if (! in_array($ticket->status, [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED], true)) {
            throw ValidationException::withMessages([
                'ticket' => ['A ticket is judged once it has been answered.'],
            ]);
        }

        $rating = (int) ($attributes['rating'] ?? 0);

        if ($rating < Ticket::SATISFACTION_MIN || $rating > Ticket::SATISFACTION_MAX) {
            throw ValidationException::withMessages([
                'rating' => ['Rate the answer from '.Ticket::SATISFACTION_MIN.' to '.Ticket::SATISFACTION_MAX.'.'],
            ]);
        }

        $comment = trim((string) ($attributes['comment'] ?? ''));

        if (mb_strlen($comment) > 500) {
            throw ValidationException::withMessages(['comment' => ['Say it in 500 characters or fewer.']]);
        }

        $ticket->forceFill([
            'satisfaction_rating' => $rating,
            'satisfaction_comment' => $comment === '' ? null : mb_substr($comment, 0, 500),
            'satisfaction_at' => now(),
        ])->save();

        return $ticket->fresh();
    }

    private function party(SuiteWorkspace $workspace, mixed $id): int
    {
        $id = (int) $id;

        $party = $id > 0
            ? Party::query()->where('workspace_id', $workspace->id)->whereKey($id)->first()
            : null;

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['The requester is a contact of this workspace.']]);
        }

        return (int) $party->id;
    }

    private function member(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $member = SuiteMember::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($member === null) {
            throw ValidationException::withMessages(['assignee_member_id' => ['That person does not hold a seat here.']]);
        }

        return (int) $member->id;
    }

    /**
     * The deadline: hours from now, by the urgency, unless the agent named one.
     */
    private function dueAt(mixed $value, string $priority): Carbon
    {
        if ($value !== null && $value !== '') {
            try {
                return Carbon::parse((string) $value);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['due_at' => ['That is not a date.']]);
            }
        }

        return now()->addHours(Ticket::SLA_HOURS[$priority] ?? 24);
    }

    /**
     * Ticket numbers come from the workspace counter, not from the highest number
     * on file: two customers who report a problem in the same second must not be
     * promised the same ticket, and a deleted ticket's number stays retired.
     */
    private function nextNumber(SuiteWorkspace $workspace): string
    {
        $next = $this->sequences->allocate(
            $workspace,
            'desk.tickets',
            fn (): int => $this->highestStored($workspace),
        );

        return self::NUMBER_PREFIX.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function highestStored(SuiteWorkspace $workspace): int
    {
        return Ticket::query()
            ->where('workspace_id', $workspace->id)
            ->where('number', 'like', self::NUMBER_PREFIX.'%')
            ->pluck('number')
            ->reduce(
                static fn (int $carry, string $number): int => max(
                    $carry,
                    (int) substr($number, strlen(self::NUMBER_PREFIX)),
                ),
                0,
            );
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
