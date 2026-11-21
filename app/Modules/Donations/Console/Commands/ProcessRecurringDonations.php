<?php

namespace App\Modules\Donations\Console\Commands;

use App\Modules\Donations\Services\DonationRecurringService;
use Illuminate\Console\Command;

class ProcessRecurringDonations extends Command
{
    protected $signature = 'donations:process-recurring {--limit= : Maximum number of plans to process}';

    protected $description = 'Charge due recurring donations from donor wallets';

    public function handle(DonationRecurringService $plans): int
    {
        $limit = $this->option('limit');

        $result = $plans->processDue($limit !== null ? (int) $limit : null);

        $this->info(sprintf(
            'Processed %d plan(s): %d donated, %d failed, %d paused.',
            $result['processed'],
            $result['donated'],
            $result['failed'],
            $result['paused'],
        ));

        return self::SUCCESS;
    }
}
