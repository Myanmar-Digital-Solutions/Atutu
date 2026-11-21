<?php

namespace App\Modules\Taxi\Console\Commands;

use App\Modules\Taxi\Services\TaxiDispatchService;
use Illuminate\Console\Command;

class SweepTaxi extends Command
{
    protected $signature = 'taxi:sweep';

    protected $description = 'Activate scheduled rides, expire offers and counters, refund unanswered rides and offline stale drivers';

    public function handle(TaxiDispatchService $dispatch): int
    {
        $result = $dispatch->sweep();

        $this->info(sprintf(
            'Activated %d scheduled ride(s), expired %d offer(s) and %d counter-offer(s), cancelled %d search(es), offlined %d driver(s).',
            $result['scheduled'],
            $result['offers'],
            $result['counters'],
            $result['rides'],
            $result['drivers'],
        ));

        return self::SUCCESS;
    }
}
