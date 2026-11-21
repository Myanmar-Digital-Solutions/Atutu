<?php

namespace App\Modules\Mingalarpar\Console\Commands;

use App\Modules\Mingalarpar\Services\MingalarparService;
use Illuminate\Console\Command;

class ExpireMingalarparCards extends Command
{
    protected $signature = 'mingalarpar:expire';

    protected $description = 'Mark Mingalarpar cards past their yearly expiry date as expired';

    public function handle(MingalarparService $service): int
    {
        $count = $service->expireOverdue();

        $this->info("Expired {$count} Mingalarpar card(s).");

        return self::SUCCESS;
    }
}
