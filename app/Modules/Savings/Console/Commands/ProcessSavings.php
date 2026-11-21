<?php

namespace App\Modules\Savings\Console\Commands;

use App\Modules\Savings\Services\SavingsService;
use Illuminate\Console\Command;

class ProcessSavings extends Command
{
    protected $signature = 'savings:process';

    protected $description = 'Accrue flexible interest and mature locked savings accounts';

    public function handle(SavingsService $savings): int
    {
        $result = $savings->processDue();

        $this->info("Accrued interest on {$result['accrued']} account(s) and matured {$result['matured']}.");

        return self::SUCCESS;
    }
}
