<?php

namespace App\Modules\Simulation\Services;

use App\Modules\Simulation\Activities\SimActivity;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Models\SimRun;
use App\Modules\Simulation\Models\SimWorld;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\ActivityRegistry;
use App\Modules\Simulation\Support\MoneyGuard;
use App\Modules\Simulation\Support\NeedEngine;
use App\Modules\Simulation\Support\Randomness;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Simulation\Support\SimGuard;
use App\Modules\Simulation\Support\SimJournal;
use App\Modules\Simulation\Support\UtilityScorer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * The director: one shared world clock, one ranked impulse per person, no script.
 *
 * A tick moves the clock forward, lets each picked-up citizen's needs decay over
 * the minutes that passed, then hands them the highest-scoring thing they can
 * actually do. The engine knows nothing about restaurants or cinema seats — it owns
 * the clock, the time and money budget of the tick, and the journal, and delegates
 * every decision to an activity that talks to the real module service behind it.
 *
 * Two properties make it safe to leave running unattended. It is bounded: at most
 * `tick.citizens` people, `tick.actions_per_citizen` attempts each, and
 * `tick.max_seconds` of wall clock, so a tick cannot overrun a scheduler minute.
 * And it is stateless between ticks: everything it remembers lives in the database,
 * so a worker that dies mid-tick costs one lost tick and nothing else.
 */
class SimulationEngine
{
    public function __construct(
        private readonly ActivityRegistry $activities,
        private readonly UtilityScorer $scorer,
        private readonly NeedEngine $needs,
        private readonly MoneyGuard $money,
        private readonly SimJournal $journal,
    ) {}

    /**
     * One scheduled step of life: advance the clock, let everyone decide.
     *
     * @throws SimulationRefusalException when the guard says the engine must not run
     */
    public function tick(?string $country = null, bool $force = false): SimRun
    {
        $country = $this->country($country);
        $this->guard($country, $force);

        $run = SimRun::begin(SimRun::MODE_TICK, SimWorld::for($country)->clock_at);
        $totals = $this->runTick($run, $country);
        $run->forceFill($totals)->save();
        $this->finish($run, $country);

        return $run->refresh();
    }

    /**
     * Replays a whole simulated day — or several — inside one run row.
     *
     * This is what makes the town watchable on demand: 288 five-minute ticks in a
     * single command, producing the same decisions the scheduler would have made,
     * because the only input is the world clock.
     */
    public function day(?string $country = null, ?int $ticks = null, bool $force = false): SimRun
    {
        $country = $this->country($country);
        $this->guard($country, $force);

        $ticks = max(1, $ticks ?? (int) config('atutu.simulation.day.ticks', 288));
        $run = SimRun::begin(SimRun::MODE_DAY, SimWorld::for($country)->clock_at);
        $totals = array_fill_keys(['citizens', 'acted', 'skipped', 'failed', 'earned', 'spent'], 0);

        for ($step = 0; $step < $ticks; $step++) {
            if (! $this->withinBudget($run, (int) config('atutu.simulation.day.max_seconds', 900))) {
                $run->update(['note' => 'Stopped after '.$step.' of '.$ticks.' ticks: wall-clock budget.']);

                break;
            }

            foreach ($this->runTick($run, $country) as $key => $value) {
                $totals[$key] += (int) $value;
            }
        }

        $run->forceFill($totals)->save();
        $this->finish($run, $country);

        return $run->refresh();
    }

    /**
     * Drives one citizen through one tick and returns what it produced.
     *
     * Public so `sim:inspect` can re-run a single person, and so the engine's
     * "one person, one decision" step can be tested without a whole town.
     *
     * @return array{citizens: int, acted: int, skipped: int, failed: int, earned: int, spent: int}
     */
    public function act(SimCitizen $citizen, SimContext $ctx): array
    {
        $empty = ['citizens' => 0, 'acted' => 0, 'skipped' => 0, 'failed' => 0, 'earned' => 0, 'spent' => 0];

        if (! $citizen->isActive() || $citizen->user === null) {
            return $empty;
        }

        $totals = $empty;
        $totals['citizens'] = 1;
        // The world row still holds the previous clock here: it is only advanced
        // once every citizen has been through, so it doubles as the tick's start.
        $this->needs->advance($citizen, Carbon::parse($ctx->world->clock_at), $ctx->now);

        if ($this->needs->isAsleep($citizen, $ctx->now)) {
            $this->touch($citizen, $ctx->now);

            return $totals;
        }

        $floor = (float) config('atutu.simulation.tick.min_score', 0.18);
        $limit = max(1, (int) config('atutu.simulation.tick.actions_per_citizen', 1));
        $ranked = $this->scorer->rank($citizen, $ctx, $this->activities->available());
        $attempted = 0;

        foreach ($ranked as $candidate) {
            if ($attempted >= $limit || $candidate['score'] < $floor) {
                break;
            }

            $attempted++;
            $outcome = $this->attempt($citizen, $ctx, $candidate['activity'], $candidate['cost'], $candidate['score']);

            if ($outcome->isActed()) {
                $this->settle($citizen, $ctx, $candidate['activity'], $outcome, $candidate['score']);
                $totals['acted'] = 1;
                $totals['earned'] = max(0, $outcome->amount);
                $totals['spent'] = max(0, -$outcome->amount);

                break;
            }

            $totals[$outcome->outcome === SimAction::OUTCOME_FAILED ? 'failed' : 'skipped'] = 1;
        }

        $this->touch($citizen, $ctx->now);

        return $totals;
    }

    /**
     * Runs one activity against the real module service, in its own transaction.
     *
     * A module that says no — sold out, closed, a validation rule, a wallet below
     * the reserve — is a citizen being refused, not an engine failure, so it becomes
     * a skip and the next option gets a turn. Anything genuinely unexpected rolls
     * the transaction back and journals a failure, which is what keeps a
     * half-written order out of a shop.
     */
    private function attempt(SimCitizen $citizen, SimContext $ctx, SimActivity $activity, int $cost, float $score): ActivityOutcome
    {
        $title = $activity->title();

        if (($reason = $activity->blocked($citizen, $ctx)) !== null) {
            return $this->decline($citizen, $activity, $ctx, $score, $reason);
        }

        if ($cost > 0 && ! $this->money->canAfford($citizen, $ctx->now, $cost)) {
            return $this->decline($citizen, $activity, $ctx, $score, (string) $this->money->denial($citizen, $ctx->now, $cost));
        }

        try {
            $outcome = DB::transaction(fn (): ActivityOutcome => $activity->perform($citizen, $ctx));

            // An activity can also change its mind inside `perform()` once it has the
            // row in hand. That refusal belongs in the journal too, or the town looks
            // idle when it was actually turned down.
            if (! $outcome->isActed()) {
                $this->journal->record($citizen, $activity, $outcome, $ctx, $score, (array) $citizen->needs);
            }

            return $outcome;
        } catch (Throwable $exception) {
            if ($this->refusedByAModule($exception)) {
                return $this->decline($citizen, $activity, $ctx, $score, $this->reasonOf($exception));
            }

            Log::warning('Simulation activity failed.', [
                'citizen' => $citizen->id,
                'action' => $activity->key(),
                'error' => $exception->getMessage(),
            ]);

            $outcome = ActivityOutcome::failed($title, $exception->getMessage());
            $this->journal->record($citizen, $activity, $outcome, $ctx, $score);

            return $outcome;
        }
    }

    /**
     * Books the result: needs relieved, budget burned, counters bumped, journal written.
     */
    private function settle(SimCitizen $citizen, SimContext $ctx, SimActivity $activity, ActivityOutcome $outcome, float $score): void
    {
        $this->needs->relieve($citizen, $outcome->satisfied, $activity->satisfies());

        if ($outcome->amount < 0) {
            $this->money->commit($citizen, $ctx->now, abs($outcome->amount));
        } elseif ($outcome->amount > 0) {
            $this->money->credit($citizen, $outcome->amount);
        }

        $counts = $citizen->todayCounts($ctx->now);
        $counts[$activity->key()] = (int) ($counts[$activity->key()] ?? 0) + 1;
        $citizen->putTodayCounts($ctx->now, $counts);
        $citizen->bumpStat('acted_total');
        $citizen->bumpStat('category:'.$activity->category());

        $this->journal->record($citizen, $activity, $outcome, $ctx, $score, (array) $citizen->needs);
    }

    /**
     * @return array{citizens: int, acted: int, skipped: int, failed: int, earned: int, spent: int}
     */
    private function runTick(SimRun $run, string $country): array
    {
        $world = SimWorld::for($country);
        $from = Carbon::parse($world->clock_at);
        $to = $from->copy()->addMinutes(max(1, (int) config('atutu.simulation.tick.minutes', 5)));

        $run->forceFill([
            'sim_from' => $run->sim_from ?? $from,
            'sim_to' => $to,
            'ticks' => (int) $run->ticks + 1,
        ])->save();

        $ctx = new SimContext(
            $world,
            $run,
            $to,
            $this->money,
            Randomness::for(0, $to->toDateString()),
            max(0, (int) config('atutu.simulation.narration.max_calls_per_run', 12)),
            app(),
        );

        $totals = array_fill_keys(['citizens', 'acted', 'skipped', 'failed', 'earned', 'spent'], 0);
        $budget = (int) config('atutu.simulation.tick.max_seconds', 50);

        foreach ($this->citizens() as $citizen) {
            if (! $this->withinBudget($run, $budget)) {
                break;
            }

            $ctx->rng = Randomness::for((int) $citizen->seed, $to->toDateString());

            try {
                foreach ($this->act($citizen, $ctx) as $key => $value) {
                    $totals[$key] += (int) $value;
                }
            } catch (Throwable $exception) {
                $totals['failed']++;

                Log::warning('Simulation lost a citizen for this tick.', [
                    'citizen' => $citizen->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->advanceWorld($world, $from, $to);

        return $totals;
    }

    /**
     * A capped, rotating slice of the population.
     *
     * `needy()` orders by least-recently-acted, so when the cap is below the
     * population size everyone still comes up within a few ticks instead of the
     * same handful generating all the traffic.
     *
     * @return Collection<int, SimCitizen>
     */
    private function citizens(): Collection
    {
        return SimCitizen::query()
            ->with('user')
            ->needy()
            ->limit(max(1, (int) config('atutu.simulation.tick.citizens', 40)))
            ->get();
    }

    private function advanceWorld(SimWorld $world, Carbon $from, Carbon $to): void
    {
        $newDay = $to->toDateString() !== $from->toDateString();

        $world->forceFill([
            'clock_at' => $to,
            'day_number' => (int) $world->day_number + ($newDay ? 1 : 0),
            'last_tick_at' => now(),
            'ticks_run' => (int) $world->ticks_run + 1,
        ])->save();

        if ($newDay) {
            $this->journal->prune();
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function decline(SimCitizen $citizen, SimActivity $activity, SimContext $ctx, float $score, string $reason): ActivityOutcome
    {
        $outcome = ActivityOutcome::skipped($activity->title(), $reason, ['activity' => $activity->key()]);
        $this->journal->record($citizen, $activity, $outcome, $ctx, $score, (array) $citizen->needs);

        return $outcome;
    }

    private function touch(SimCitizen $citizen, Carbon $clock): void
    {
        // The clock is simulated, so `last_act_at` is stored on the citizen's own
        // timeline and the rotation in `needy()` follows the town, not the server.
        $citizen->forceFill(['last_act_at' => $clock])->save();
    }

    private function withinBudget(SimRun $run, int $seconds): bool
    {
        $started = $run->started_at === null ? now() : Carbon::parse($run->started_at);

        return $started->diffInSeconds(now(), absolute: true) < max(1, $seconds);
    }

    private function finish(SimRun $run, string $country): void
    {
        $run->forceFill([
            'finished_at' => now(),
            'stats' => [
                'country' => $country,
                'world_clock' => (string) SimWorld::for($country)->clock_at,
                'activities' => count($this->activities->available()),
            ],
        ])->save();
    }

    private function country(?string $country): string
    {
        return strtoupper((string) ($country ?: config('atutu.simulation.countries.0', 'MM')));
    }

    private function guard(string $country, bool $force): void
    {
        if (($refusal = SimGuard::runnable($country, $force)) !== null) {
            throw new SimulationRefusalException($refusal);
        }
    }

    private function refusedByAModule(Throwable $exception): bool
    {
        return $exception instanceof ValidationException
            || $exception instanceof HttpException
            || $exception instanceof InvalidArgumentException;
    }

    private function reasonOf(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            $errors = $exception->errors();
            $first = reset($errors);

            return mb_substr((string) ($first[0] ?? $exception->getMessage()), 0, 180);
        }

        return mb_substr($exception->getMessage(), 0, 180);
    }
}
