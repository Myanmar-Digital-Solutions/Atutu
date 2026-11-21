<?php

namespace App\Console\Commands;

use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Services\SimulationEngine;
use App\Modules\Simulation\Services\SimulationRefusalException;
use Illuminate\Console\Command;
use Throwable;

class SimDayCommand extends Command
{
    protected $signature = 'sim:day
        {--ticks= : Ticks to replay (default: a full 288-tick day)}
        {--country= : Market code, e.g. MM}
        {--force : Run even when the simulation guard would refuse}';

    protected $description = 'Replay simulated days and report what the town did';

    public function handle(SimulationEngine $engine): int
    {
        try {
            $run = $engine->day(
                $this->option('country') !== null ? (string) $this->option('country') : null,
                $this->option('ticks') !== null ? (int) $this->option('ticks') : null,
                (bool) $this->option('force'),
            );
        } catch (SimulationRefusalException|Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['metric', 'value'],
            [
                ['run', '#'.$run->id],
                ['mode', (string) $run->mode],
                ['ticks', (int) $run->ticks],
                ['citizens', (int) $run->citizens],
                ['acted', (int) $run->acted],
                ['skipped', (int) $run->skipped],
                ['failed', (int) $run->failed],
                ['earned', (int) $run->earned],
                ['spent', (int) $run->spent],
                ['world clock', (string) $run->stats['world_clock']],
            ],
        );

        $busy = SimAction::query()
            ->where('run_id', $run->id)
            ->where('outcome', SimAction::OUTCOME_ACTED)
            ->selectRaw('action_key, COUNT(*) AS total')
            ->groupBy('action_key')
            ->orderByDesc('total')
            ->limit(12)
            ->pluck('total', 'action_key')
            ->all();

        if ($busy !== []) {
            $this->line('Most acted:');
            foreach ($busy as $key => $total) {
                $this->line('  '.$key.': '.$total);
            }
        }

        return self::SUCCESS;
    }
}
