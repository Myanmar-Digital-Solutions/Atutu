<?php

namespace App\Modules\Desk\Support;

use App\Modules\Desk\Models\CannedResponse;
use App\Modules\Desk\Models\SlaPolicy;
use App\Modules\Desk\Models\Thread;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Suite\Models\SuiteMember;

/**
 * The JSON shape Desk hands out.
 *
 * A ticket shows who it is for and who owns it; a thread shows who said it.
 * Nothing personal travels beyond the screens that own the relationship.
 */
final class DeskPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function ticket(Ticket $ticket): array
    {
        return [
            'id' => (int) $ticket->id,
            'number' => $ticket->number,
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'channel' => $ticket->channel,
            'is_overdue' => $ticket->isOverdue(),
            'due_at' => $ticket->due_at?->toIso8601String(),
            'first_response_at' => $ticket->first_response_at?->toIso8601String(),
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'closed_at' => $ticket->closed_at?->toIso8601String(),
            'resolution' => $ticket->resolution,
            'satisfaction' => $ticket->satisfaction_rating === null ? null : [
                'rating' => (int) $ticket->satisfaction_rating,
                'comment' => $ticket->satisfaction_comment,
                'given_at' => $ticket->satisfaction_at?->toIso8601String(),
            ],
            'sla' => [
                'policy' => $ticket->policy === null ? null : [
                    'id' => (int) $ticket->policy->id,
                    'name' => $ticket->policy->name,
                ],
                'first_response_due_at' => $ticket->first_response_due_at?->toIso8601String(),
                'resolution_due_at' => $ticket->resolution_due_at?->toIso8601String(),
                'first_response_breached_at' => $ticket->first_response_breached_at?->toIso8601String(),
                'resolution_breached_at' => $ticket->resolution_breached_at?->toIso8601String(),
                'is_breached' => $ticket->isBreached(),
                'clock' => self::clock($ticket),
            ],
            'party' => $ticket->party === null ? null : [
                'id' => (int) $ticket->party->id,
                'name' => $ticket->party->name,
                'kind' => $ticket->party->kind,
            ],
            'assignee' => self::member($ticket->assignee),
            'created_by' => self::member($ticket->creator),
            'created_at' => $ticket->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function thread(Thread $thread): array
    {
        return [
            'id' => (int) $thread->id,
            'ticket_id' => (int) $thread->ticket_id,
            'kind' => $thread->kind,
            'body' => $thread->body,
            'author' => self::member($thread->author),
            'created_at' => $thread->created_at?->toIso8601String(),
        ];
    }

    /**
     * An answer the desk keeps, with the tally of how much it is used.
     *
     * @return array<string, mixed>
     */
    public static function cannedResponse(CannedResponse $response): array
    {
        return [
            'id' => (int) $response->id,
            'title' => $response->title,
            'code' => $response->code,
            'kind' => $response->kind,
            'body' => $response->body,
            'uses' => (int) $response->uses,
            'created_by' => self::member($response->creator),
            'updated_at' => $response->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Whether the promise on this ticket is still being counted: `none` when no
     * policy measures it, `paused` while it waits on the customer, `settled` once
     * the work is done, and `running` while the team still owes an answer.
     */
    private static function clock(Ticket $ticket): string
    {
        if ($ticket->sla_policy_id === null) {
            return 'none';
        }

        if ($ticket->isOnHold()) {
            return 'paused';
        }

        return in_array($ticket->status, Ticket::OPEN_STATUSES, true) ? 'running' : 'settled';
    }

    /**
     * A promise the shop wrote, spelled out.
     *
     * @return array<string, mixed>
     */
    public static function policy(SlaPolicy $policy): array
    {
        return [
            'id' => (int) $policy->id,
            'name' => $policy->name,
            'status' => $policy->status,
            'position' => (int) $policy->position,
            'priorities' => $policy->priorities(),
            'channels' => $policy->channels(),
            'first_response_mins' => $policy->first_response_mins === null ? null : (int) $policy->first_response_mins,
            'resolution_mins' => $policy->resolution_mins === null ? null : (int) $policy->resolution_mins,
            'work_week' => $policy->workDays(),
            'work_start' => $policy->work_start,
            'work_end' => $policy->work_end,
            'business_hours' => $policy->tracksBusinessHours(),
            'pause_statuses' => $policy->pauseStatuses(),
            'escalate_priority' => $policy->escalate_priority,
            'escalate_to' => $policy->escalate_to_member_id === null ? null : [
                'id' => (int) $policy->escalate_to_member_id,
                'name' => $policy->escalateTo?->user?->name,
            ],
            'updated_at' => $policy->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function member(?SuiteMember $member): ?array
    {
        return $member === null ? null : [
            'id' => (int) $member->id,
            'name' => $member->user?->name,
            'role' => $member->role,
        ];
    }
}
