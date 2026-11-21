<?php

namespace App\Modules\BusinessAccounts\Console\Commands;

use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use Illuminate\Console\Command;

class ExpireBusinessAccounts extends Command
{
    protected $signature = 'business-accounts:expire';

    protected $description = 'Expire overdue business plans and add-ons';

    public function handle(BusinessAccountService $accounts): int
    {
        $count = $accounts->expireOverdue();

        $this->info('Expired business account items for '.$count.' shop(s).');

        return self::SUCCESS;
    }
}
