<?php

namespace App\Modules\BusinessAccounts\Console\Commands;

use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use Illuminate\Console\Command;

class RemindBusinessAccountExpiry extends Command
{
    protected $signature = 'business-accounts:remind';

    protected $description = 'Send expiry reminders for business plans and add-ons';

    public function handle(BusinessAccountService $accounts): int
    {
        $count = $accounts->sendExpiryReminders();

        $this->info('Sent '.$count.' expiry reminder(s).');

        return self::SUCCESS;
    }
}
