<?php

namespace App\Modules\Simulation\Support;

use App\Modules\Simulation\Models\SimRun;
use App\Modules\Simulation\Models\SimWorld;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;

/**
 * Everything one citizen may look at while deciding what to do.
 *
 * The clock here is simulated, never `now()`, because a replayed Tuesday must
 * behave like the real one. The catalogue memo lives on the context so twenty
 * citizens asking for a cinema showtime in the same tick run one query, not twenty.
 */
final class SimContext
{
    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(
        public readonly SimWorld $world,
        public readonly SimRun $run,
        public readonly Carbon $now,
        public readonly MoneyGuard $money,
        public Randomness $rng,
        public int $aiBudget,
        private readonly Container $container,
    ) {}

    public function service(string $class): mixed
    {
        return $this->container->make($class);
    }

    /**
     * Compute once per run and hand the same value to every citizen after it.
     *
     * @template T
     *
     * @param  Closure(): T  $factory
     * @return T
     */
    public function memo(string $key, Closure $factory): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $factory();
        }

        return $this->memo[$key];
    }

    public function hour(): int
    {
        return (int) $this->now->format('G');
    }

    public function minuteOfDay(): int
    {
        return (int) $this->now->format('G') * 60 + (int) $this->now->format('i');
    }

    /** 0 = Sunday, in step with Carbon and with `work_days` stored on routines. */
    public function weekday(): int
    {
        return (int) $this->now->dayOfWeek;
    }

    public function isWeekend(): bool
    {
        return in_array($this->weekday(), [0, 6], true);
    }

    public function clock(): string
    {
        return $this->now->format('H:i');
    }

    public function spendAiBudget(): bool
    {
        if ($this->aiBudget <= 0) {
            return false;
        }

        $this->aiBudget--;

        return true;
    }
}
