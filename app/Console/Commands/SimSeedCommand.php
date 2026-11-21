<?php

namespace App\Console\Commands;

use App\Modules\Simulation\Services\CitizenFactory;
use App\Modules\Simulation\Services\SimulationRefusalException;
use Illuminate\Console\Command;
use Throwable;

class SimSeedCommand extends Command
{
    protected $signature = 'sim:seed
        {--count= : Number of citizens to seed (default: configured town size)}
        {--country= : Market code, e.g. MM}
        {--force : Run even when the simulation guard would refuse}';

    protected $description = 'Seed the simulated town of citizens';

    public function handle(CitizenFactory $factory): int
    {
        try {
            $stats = $factory->seed(
                $this->option('country') !== null ? (string) $this->option('country') : null,
                $this->option('count') !== null ? (int) $this->option('count') : null,
                (bool) $this->option('force'),
            );
        } catch (SimulationRefusalException|Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Town seeded: '.$stats['created'].' created, '.$stats['claimed'].' claimed, '
            .$stats['skipped'].' skipped, '.$stats['friends'].' friendships, '
            .$stats['jobs'].' jobs, '.$stats['funded'].' wallets funded.');

        return self::SUCCESS;
    }
}
