<?php

namespace App\Modules\TripAlerts\Console\Commands;

use App\Modules\TripAlerts\Services\TripAlertService;
use Illuminate\Console\Command;

class ExpireTripAlerts extends Command
{
    protected $signature = 'trip-alerts:expire';

    protected $description = 'Close arrival alerts whose reminder window has passed';

    public function handle(TripAlertService $alerts): int
    {
        $expired = $alerts->expireStale();

        $this->info("Expired {$expired} arrival alerts.");

        return self::SUCCESS;
    }
}
