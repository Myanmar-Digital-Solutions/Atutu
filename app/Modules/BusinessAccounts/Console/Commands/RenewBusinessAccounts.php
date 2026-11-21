<?php

namespace App\Modules\BusinessAccounts\Console\Commands;

use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use Illuminate\Console\Command;

class RenewBusinessAccounts extends Command
{
    protected $signature = 'business-accounts:renew';

    protected $description = 'Renew business plans and add-ons that are due and funded';

    public function handle(BusinessAccountService $accounts): int
    {
        $result = $accounts->renewDueSubscriptions();

        $this->info('Renewed '.$result['renewed'].' business account item(s); '.$result['failed'].' failed.');

        return self::SUCCESS;
    }
}
