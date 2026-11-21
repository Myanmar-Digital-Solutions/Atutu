<?php

namespace App\Modules\Shorts\Console\Commands;

use App\Modules\Shorts\Services\ShortBonuses;
use Illuminate\Console\Command;

class PayShortBonuses extends Command
{
    protected $signature = 'shorts:pay-bonuses {--limit=200 : Entries to attempt in one run}';

    protected $description = 'Settle queued Shorts play bonuses once platform revenue can cover them';

    public function handle(ShortBonuses $bonuses): int
    {
        $paid = $bonuses->payoutPending((int) $this->option('limit'));

        $this->info("Paid {$paid} Shorts play bonus(es).");

        return self::SUCCESS;
    }
}
