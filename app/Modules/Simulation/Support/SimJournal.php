<?php

namespace App\Modules\Simulation\Support;

use App\Modules\Simulation\Activities\SimActivity;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use Illuminate\Support\Carbon;

/**
 * Writes the life journal: one row per decision, including the declined ones.
 *
 * Every row carries the simulated hour it happened at, the score that put it first,
 * the needs as they stood, and — when money moved — the entity and counterparty it
 * moved against. That is enough to answer "why does this person own three fans?"
 * from the database alone, which is the point: the engine is debuggable because its
 * reasoning is stored next to its results.
 */
final class SimJournal
{
    public function __construct(private readonly Narrator $narrator) {}

    /**
     * @param  array<string, float>  $needs
     */
    public function record(
        SimCitizen $citizen,
        SimActivity $activity,
        ActivityOutcome $outcome,
        SimContext $ctx,
        float $score = 0.0,
        array $needs = [],
    ): SimAction {
        $line = null;

        if ($outcome->isActed()) {
            $template = $this->narrator->template(
                $citizen,
                $activity,
                $ctx->clock(),
                $this->facts($outcome),
            );

            $line = $this->narrator->polish($template, $citizen, $ctx) ?? $template;
        }

        return SimAction::query()->create([
            'citizen_id' => $citizen->id,
            'run_id' => $ctx->run->id,
            'category' => $activity->category(),
            'action_key' => $activity->key(),
            'module' => $activity->module(),
            'outcome' => $outcome->outcome,
            'title' => mb_substr($outcome->title, 0, 180),
            'narrative' => $line ?? $outcome->narrative,
            'amount' => $outcome->amount,
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
            'entity_type' => $outcome->entityType,
            'entity_id' => $outcome->entityId,
            'counterparty_user_id' => $outcome->counterpartyUserId,
            'score' => $score,
            'duration_minutes' => $outcome->durationMinutes ?: $activity->minutes(),
            'needs' => $needs,
            'metadata' => $outcome->metadata,
            'error' => $outcome->error,
            'sim_at' => $ctx->now,
        ]);
    }

    /**
     * The journal is the product for a demo town, not an infinite append log: a
     * market that has been running for a year would otherwise hold millions of
     * sentences nobody re-reads.
     */
    public function prune(?Carbon $olderThan = null): int
    {
        $days = max(1, (int) config('atutu.simulation.journal_retention_days', 120));

        return SimAction::query()->where('sim_at', '<', $olderThan ?? now()->subDays($days))->delete();
    }

    /**
     * What the narrator is allowed to say about this decision. A named subject is
     * what turns "ran an errand" into "picked up rice at Shein We Yaears", and the
     * amount is the one part of a diary line that must never be invented.
     *
     * The rest of the metadata travels with it: an activity that worked on a named
     * patient, venue or tour says so there, and a line that ignores it can only
     * guess. Every value here already sits in the journal row.
     *
     * @return array<string, mixed>
     */
    private function facts(ActivityOutcome $outcome): array
    {
        $facts = $outcome->metadata;
        $facts['subject'] = (string) ($outcome->metadata['subject'] ?? $outcome->title);

        // The diary amount is the wallet leg and nothing else: a metadata figure
        // with the same name is a quote or a tip, and the line would claim income
        // the town never booked.
        unset($facts['amount']);

        if ($outcome->amount !== 0) {
            $facts['amount'] = $outcome->amount;
        }

        return $facts;
    }
}
