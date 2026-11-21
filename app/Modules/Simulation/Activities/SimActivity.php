<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * One thing a person can do with their day.
 *
 * A subclass describes itself (which needs it relieves, when it is plausible, what
 * it costs) and implements `perform()` by calling the same module service a member
 * would hit through the API. The description is what the scorer ranks; `perform()`
 * is what the platform records. Nothing here writes to another module's tables
 * directly, so a simulated order is a real order with real stock, fees and ledger.
 */
abstract class SimActivity
{
    abstract public function key(): string;

    abstract public function title(): string;

    /**
     * One of SimAction::CATEGORY_*.
     */
    abstract public function category(): string;

    /**
     * The module whose service this activity drives, for the journal filter.
     */
    public function module(): ?string
    {
        return null;
    }

    /**
     * The `profession` values this activity belongs to, e.g. ['doctor'].
     *
     * An empty list means every citizen can consider it; a non-empty one keeps
     * the option out of the ranking of anyone whose persona is not listed, so a
     * doctor treats patients and a taxi driver drives without either ever scoring
     * the other's work.
     *
     * @return list<string>
     */
    public function professions(): array
    {
        return [];
    }

    /**
     * Needs this activity relieves, and how many points at most.
     *
     * @return array<string, float>
     */
    abstract public function satisfies(): array;

    /**
     * Personality pull: trait name => how strongly this persona wants it.
     *
     * @return array<string, float>
     */
    public function traits(): array
    {
        return [];
    }

    /**
     * Hour ranges when doing this is believable, e.g. [[11,14],[18,22]] for lunch
     * and dinner. An empty list means the activity is never time-bound.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[0, 24]];
    }

    public function earns(): bool
    {
        return false;
    }

    /**
     * Expected wall-clock cost, used only to rank. `perform()` decides the real one.
     */
    public function estimateCost(SimCitizen $citizen, SimContext $ctx): int
    {
        return 0;
    }

    /**
     * Expected take, so a broke citizen prefers a shift over a walk.
     */
    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 0;
    }

    /**
     * Anything that must exist before this is worth attempting.
     *
     * @return string|null a reason for the journal, or null to proceed
     */
    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        return null;
    }

    abstract public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome;

    /**
     * How long the citizen is busy, which is how the clock moves on for them.
     */
    public function minutes(): int
    {
        return 60;
    }

    /**
     * How many times this action already ran on the current simulated day.
     *
     * Subclasses cap themselves with it — one shift, two job applications, one hire —
     * because the clock advances in five-minute steps and an uncapped person would
     * work eighty shifts a day.
     */
    final protected function usedToday(SimCitizen $citizen, SimContext $ctx): int
    {
        return (int) ($citizen->todayCounts($ctx->now)[$this->key()] ?? 0);
    }

    final public function fitsClock(SimContext $ctx): bool
    {
        $hour = $ctx->hour();

        foreach ($this->hours() as [$from, $to]) {
            if ($to <= $from) {
                // A window that wraps midnight, e.g. a night market from 22:00.
                if ($hour >= $from || $hour < $to) {
                    return true;
                }

                continue;
            }

            if ($hour >= $from && $hour < $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * 0..1 — how many of this activity's own need weights are currently sore.
     *
     * @param  array<string, float>  $needs
     */
    final public function drive(array $needs): float
    {
        $weights = $this->satisfies();

        if ($weights === []) {
            return 0.0;
        }

        $total = 0.0;
        $possible = 0.0;

        foreach ($weights as $need => $relief) {
            $possible += min(1.0, (float) $relief / 60);
            $total += Needs::urgency((float) ($needs[$need] ?? 0)) * min(1.0, (float) $relief / 60);
        }

        return $possible <= 0 ? 0.0 : $total / $possible;
    }
}
