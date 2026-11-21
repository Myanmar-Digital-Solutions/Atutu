<?php

namespace App\Modules\Desk\Services;

use App\Modules\Desk\Models\SlaPolicy;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Suite\Models\SuiteWorkspace;

/**
 * Reading the desk back as numbers.
 *
 * Nothing here is stored: a ticket is late because its deadline passed, an
 * agent is loaded because tickets still belong to them. First response is
 * counted from when the ticket was created, resolution from when it was
 * resolved — both in hours, so the merchant can compare a quiet week with a
 * loud one. Whether a promise was kept is the one number the desk writes down
 * rather than recomputes, because a rule edited afterwards must not rewrite
 * what the team owed the customer then. The other written number is the customer's
 * own verdict, which no amount of arithmetic can stand in for.
 */
class ReportsService
{
    public function overview(SuiteWorkspace $workspace): array
    {
        $all = Ticket::query()
            ->where('workspace_id', $workspace->id)
            ->get([
                'id',
                'status',
                'priority',
                'assignee_member_id',
                'due_at',
                'sla_policy_id',
                'first_response_breached_at',
                'resolution_breached_at',
                'satisfaction_rating',
                'created_at',
            ]);

        $open = $all->filter(fn (Ticket $ticket): bool => in_array($ticket->status, Ticket::OPEN_STATUSES, true))->values();

        $byStatus = array_fill_keys(Ticket::STATUSES, 0);
        $byPriority = array_fill_keys(Ticket::PRIORITIES, 0);
        $agents = [];

        foreach ($all as $ticket) {
            $byStatus[$ticket->status]++;
        }

        foreach ($open as $ticket) {
            $byPriority[$ticket->priority]++;

            if ($ticket->assignee_member_id !== null) {
                $agents[$ticket->assignee_member_id] = ($agents[$ticket->assignee_member_id] ?? 0) + 1;
            }
        }

        $overdue = $open->filter(fn (Ticket $ticket): bool => $ticket->isOverdue())->count();
        $unassigned = $open->whereNull('assignee_member_id')->count();

        // A settled ticket has either kept its promise or broken it; a live one that
        // is only late can still be saved, so the two are told apart. Compliance is
        // measured over what the desk has finished, which is what a customer sees.
        $breached = $all->filter(static fn (Ticket $ticket): bool => $ticket->isBreached());
        $settled = $all->reject(fn (Ticket $ticket): bool => in_array($ticket->status, Ticket::OPEN_STATUSES, true));
        $settledBreached = $settled->filter(static fn (Ticket $ticket): bool => $ticket->isBreached())->count();

        // What the customers who answered said. A ticket that came back has its
        // earlier verdict withdrawn with the fix, so only a settled ticket's rating
        // counts — and the rate is printed beside the average, because forty out of
        // four hundred is not the same score as forty out of forty-five.
        $rated = $settled->reject(static fn (Ticket $ticket): bool => $ticket->satisfaction_rating === null);
        $byRating = array_fill_keys(range(Ticket::SATISFACTION_MIN, Ticket::SATISFACTION_MAX), 0);

        foreach ($rated as $ticket) {
            $byRating[(int) $ticket->satisfaction_rating]++;
        }

        // Counted by the moment of resolution, not the status now: a ticket that
        // was resolved and later closed still tells the merchant how long it took.
        $resolved = Ticket::query()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('resolved_at')
            ->orderByDesc('resolved_at')
            ->limit(200)
            ->get(['created_at', 'resolved_at', 'first_response_at']);

        $resolutionHours = [];
        $responseHours = [];

        foreach ($resolved as $ticket) {
            $resolutionHours[] = max(0.0, $ticket->created_at->floatDiffInHours($ticket->resolved_at));

            if ($ticket->first_response_at !== null) {
                $responseHours[] = max(0.0, $ticket->created_at->floatDiffInHours($ticket->first_response_at));
            }
        }

        return [
            'open' => $open->count(),
            'overdue' => $overdue,
            'unassigned' => $unassigned,
            'sla' => [
                'policies' => SlaPolicy::query()->where('workspace_id', $workspace->id)->active()->count(),
                'measured' => $open->whereNotNull('sla_policy_id')->count(),
                'breached' => $breached->count(),
                'breached_open' => $breached->filter(
                    fn (Ticket $ticket): bool => in_array($ticket->status, Ticket::OPEN_STATUSES, true),
                )->count(),
                'compliance' => $settled->isEmpty()
                    ? null
                    : round(100 * ($settled->count() - $settledBreached) / $settled->count(), 1),
            ],
            'by_status' => $byStatus,
            'by_priority' => $byPriority,
            'agent_load' => collect($agents)
                ->map(static fn (int $count, int $memberId): array => ['member_id' => $memberId, 'open' => $count])
                ->sortByDesc('open')
                ->values()
                ->all(),
            'resolved_recent' => count($resolutionHours),
            'avg_resolution_hours' => $this->average($resolutionHours),
            'avg_first_response_hours' => $this->average($responseHours),
            'satisfaction' => [
                'settled' => $settled->count(),
                'rated' => $rated->count(),
                'average' => $rated->isEmpty()
                    ? null
                    : round((float) $rated->sum(static fn (Ticket $ticket): int => (int) $ticket->satisfaction_rating) / $rated->count(), 2),
                'response_rate' => $settled->isEmpty()
                    ? null
                    : round(100 * $rated->count() / $settled->count(), 1),
                'by_rating' => $byRating,
            ],
        ];
    }

    /**
     * @param  list<float>  $hours
     */
    private function average(array $hours): ?float
    {
        if ($hours === []) {
            return null;
        }

        return round(array_sum($hours) / count($hours), 1);
    }
}
