<?php

namespace App\Modules\Chat\Console\Commands;

use App\Modules\Chat\Services\LocationShareService;
use Illuminate\Console\Command;

class ExpireLocationShares extends Command
{
    protected $signature = 'locations:expire';

    protected $description = 'Close live location shares whose sharing window has ended';

    public function handle(LocationShareService $locations): int
    {
        $count = $locations->expireDue();

        $this->info("Expired {$count} live location share(s).");

        return self::SUCCESS;
    }
}
