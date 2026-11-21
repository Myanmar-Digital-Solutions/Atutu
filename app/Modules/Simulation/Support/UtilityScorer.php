<?php

namespace App\Modules\Simulation\Support;

use App\Modules\Simulation\Activities\SimActivity;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;

/**
 * Turns needs into a ranked shortlist.
 *
 * The score is a product, not a sum, so any single disqualifier silences an
 * option: a cinema ticket at 3am, a holiday when the wallet is empty, or the fifth
 * coffee of the day all fall to near zero instead of competing. Nothing here knows
 * what an activity does — that is `perform()`'s problem once the ranking is settled.
 */
final class UtilityScorer
{
    public function __construct(private readonly MoneyGuard $money) {}

    /**
     * @param  list<SimActivity>  $activities
     * @return list<array{activity: SimActivity, score: float, cost: int, gain: int}>
     */
    public function rank(SimCitizen $citizen, SimContext $ctx, array $activities): array
    {
        $needs = Needs::normalize($citizen->needs);
        $weights = (array) config('atutu.simulation.actions.weights', []);
        $jitter = (float) config('atutu.simulation.tick.jitter', 0.3);
        $remaining = $this->money->remaining($citizen, $ctx->now);
        $ranked = [];

        foreach ($activities as $activity) {
            $professions = $activity->professions();

            if ($professions !== [] && ! in_array((string) $citizen->personaValue('profession'), $professions, true)) {
                continue;
            }

            $cost = max(0, $activity->estimateCost($citizen, $ctx));
            $gain = max(0, $activity->estimateGain($citizen, $ctx));
            $score = $activity->drive($needs);

            if ($score <= 0) {
                continue;
            }

            $score *= $this->traitFit($citizen, $activity);
            $score *= $this->timeFit($citizen, $activity, $ctx);
            $score *= $this->walletFit($activity, $cost, $gain, $needs, $remaining);
            $score *= (float) ($weights[$activity->category()] ?? 1.0);
            $score *= $this->novelty($citizen, $activity, $ctx);
            $score *= max(0.05, 1 + ($jitter * $ctx->rng->drift($activity->key())));

            if ($score > 0) {
                $ranked[] = ['activity' => $activity, 'score' => round($score, 4), 'cost' => $cost, 'gain' => $gain];
            }
        }

        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $ranked;
    }

    private function traitFit(SimCitizen $citizen, SimActivity $activity): float
    {
        $traits = $activity->traits();

        if ($traits === []) {
            return 1.0;
        }

        $persona = (array) $citizen->personaValue('traits', []);
        $pull = 0.0;

        foreach ($traits as $trait => $strength) {
            $pull += ((float) ($persona[$trait] ?? 0.5)) * (float) $strength;
        }

        return 0.75 + (0.5 * min(1.0, $pull / max(1, count($traits))));
    }

    private function timeFit(SimCitizen $citizen, SimActivity $activity, SimContext $ctx): float
    {
        if (! $activity->fitsClock($ctx)) {
            return 0.12;
        }

        // A punctual person leans harder into the right hour instead of drifting.
        $traits = (array) $citizen->personaValue('traits', []);
        $punctual = (float) ($traits['punctual'] ?? 0.5);

        return 1 + (0.15 * $punctual);
    }

    /**
     * Whether this purchase is compatible with what is left in the wallet, and how
     * much a paycheck would help when the money need is already screaming.
     */
    private function walletFit(SimActivity $activity, int $cost, int $gain, array $needs, int $remaining): float
    {
        if ($activity->earns()) {
            $pressure = Needs::urgency((float) $needs[Needs::MONEY]);

            return 1 + ($pressure * 1.6) + ($gain > 0 ? min(0.5, $gain / 2000000) : 0);
        }

        if ($cost <= 0) {
            return 1.0;
        }

        if ($cost > $remaining) {
            return 0.0;
        }

        return 0.6 + (0.4 * (1 - $cost / max(1, $remaining)));
    }

    /**
     * Repetition is boring, and a town that only ever goes to the cinema is not a
     * town. Paid work and eating are exempt: people do those every day.
     */
    private function novelty(SimCitizen $citizen, SimActivity $activity, SimContext $ctx): float
    {
        if (in_array($activity->category(), [SimAction::CATEGORY_WORK, SimAction::CATEGORY_FOOD], true)) {
            return 1.0;
        }

        $seen = (int) ($citizen->todayCounts($ctx->now)[$activity->key()] ?? 0);

        return $seen <= 0 ? 1.0 : max(0.15, 1 / (1 + $seen));
    }
}
