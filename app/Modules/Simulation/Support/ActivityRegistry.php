<?php

namespace App\Modules\Simulation\Support;

use App\Modules\MiniApps\Platform\ClassLocator;
use App\Modules\Simulation\Activities\SimActivity;

/**
 * The catalogue of things citizens can do.
 *
 * Dropping a class into `Activities` is the only registration step, so adding a
 * new habit to the town means adding one file — no table, no admin form, no
 * registry array to remember. `simulation.actions.disabled` switches an activity
 * off when a module it leans on is turned off for the market.
 */
final class ActivityRegistry
{
    /** @var array<string, SimActivity>|null */
    private ?array $activities = null;

    public function __construct(private readonly ClassLocator $locator) {}

    /**
     * @return array<string, SimActivity>
     */
    public function all(): array
    {
        if ($this->activities !== null) {
            return $this->activities;
        }

        $activities = [];

        foreach ($this->locator->implementing(SimActivity::class, 'app/Modules/Simulation/Activities/*.php') as $class) {
            // The glob also matches the abstract base class the others extend.
            if ($class === SimActivity::class) {
                continue;
            }

            $activity = app()->make($class);

            if (! $activity instanceof SimActivity) {
                continue;
            }

            $activities[$activity->key()] = $activity;
        }

        ksort($activities);

        return $this->activities = $activities;
    }

    /**
     * @return list<SimActivity>
     */
    public function available(): array
    {
        $disabled = array_flip((array) config('atutu.simulation.actions.disabled', []));

        return array_values(array_filter(
            $this->all(),
            static fn (SimActivity $activity): bool => ! isset($disabled[$activity->key()]),
        ));
    }

    public function find(string $key): ?SimActivity
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->all());
    }
}
