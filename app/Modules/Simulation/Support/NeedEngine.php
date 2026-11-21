<?php

namespace App\Modules\Simulation\Support;

use App\Modules\Simulation\Models\SimCitizen;
use Illuminate\Support\Carbon;

/**
 * How a day wears on a person.
 *
 * Needs rise for every simulated hour the citizen is awake and only money is
 * derived rather than decayed — a wallet is a fact, and pretending otherwise lets
 * a citizen "feel" solvent while the ledger says they are not. Sleep is subtracted
 * from the awake hours so an overnight shift costs energy twice what an evening one
 * does, which is the whole reason shift timing matters.
 */
final class NeedEngine
{
    public function __construct(private readonly MoneyGuard $money) {}

    public function advance(SimCitizen $citizen, Carbon $from, Carbon $to): array
    {
        $minutes = max(0, (int) $from->diffInMinutes($to, absolute: true));
        $needs = Needs::normalize($citizen->needs);
        $step = max(1, intdiv($minutes, 1440));
        $awake = 0.0;
        $asleep = 0.0;

        for ($elapsed = 0; $elapsed < $minutes; $elapsed += $step) {
            $at = $from->copy()->addMinutes(min($step, $minutes - $elapsed));

            if ($this->isAsleep($citizen, $at)) {
                $asleep += $step / 60;
            } else {
                $awake += $step / 60;
            }
        }

        $modifiers = $this->modifiers($citizen);

        foreach (Needs::HOURLY_RISE as $need => $rate) {
            $needs[$need] = Needs::clamp($needs[$need] + $rate * $awake * ($modifiers[$need] ?? 1));
        }

        $recovery = (float) config('atutu.simulation.needs.sleep_recovery_per_hour', 9);
        $needs[Needs::ENERGY] = Needs::clamp($needs[Needs::ENERGY] - $recovery * $asleep);
        $needs[Needs::MONEY] = $this->moneyPressure($citizen);

        $citizen->needs = $needs;

        return $needs;
    }

    /**
     * Wallets, not wishful thinking: 100 means nothing free to spend, 0 means a
     * cushion three times the daily spending ceiling.
     */
    public function moneyPressure(SimCitizen $citizen): float
    {
        $target = max(1, 3 * (int) config('atutu.simulation.money.max_spend_per_day', 100000));

        return Needs::clamp(100 - (($this->money->spendable($citizen) / $target) * 100));
    }

    /**
     * @param  array<string, float>  $satisfied
     * @return array<string, float>
     */
    public function relieve(SimCitizen $citizen, array $satisfied, array $fallback = []): array
    {
        $needs = Needs::normalize($citizen->needs);

        foreach (($satisfied !== [] ? $satisfied : $fallback) as $need => $points) {
            if (! isset($needs[$need])) {
                continue;
            }

            $needs[$need] = Needs::clamp($needs[$need] - (float) $points);
        }

        $citizen->needs = $needs;

        return $needs;
    }

    public function isAsleep(SimCitizen $citizen, Carbon $at): bool
    {
        $start = (int) $citizen->routineValue('sleep_start', 23);
        $end = (int) $citizen->routineValue('sleep_end', 6);
        $hour = (int) $at->format('G');

        return $start === $end ? false : ($start < $end ? ($hour >= $start && $hour < $end) : ($hour >= $start || $hour < $end));
    }

    public function sleepWindow(SimCitizen $citizen): string
    {
        return sprintf('%02d:00-%02d:00', (int) $citizen->routineValue('sleep_start', 23), (int) $citizen->routineValue('sleep_end', 6));
    }

    /**
     * Personality changes metabolism, not physics: a sociable person gets lonely
     * faster, a curious one gets restless for something new faster.
     *
     * @return array<string, float>
     */
    private function modifiers(SimCitizen $citizen): array
    {
        $traits = (array) $citizen->personaValue('traits', []);
        $trait = static fn (string $key): float => (float) ($traits[$key] ?? 0.5);

        return [
            Needs::ENERGY => 0.85 + (0.3 * $trait('industrious')),
            Needs::HUNGER => 0.9 + (0.2 * $trait('hedonist')),
            Needs::SOCIAL => 0.6 + (0.8 * $trait('social')),
            Needs::LEISURE => 0.6 + (0.8 * $trait('hedonist')),
            Needs::GROWTH => 0.6 + (0.8 * $trait('curious')),
            Needs::SHELTER => 1.0,
        ];
    }
}
