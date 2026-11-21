<?php

namespace App\Modules\BusinessAccounts\Console\Commands;

use App\Modules\BusinessAccounts\Services\BusinessBroadcastService;
use Illuminate\Console\Command;

class DispatchBusinessBroadcasts extends Command
{
    protected $signature = 'business-broadcasts:dispatch';

    protected $description = 'Send business broadcasts whose scheduled time has arrived';

    public function handle(BusinessBroadcastService $broadcasts): int
    {
        $result = $broadcasts->dispatchDue(
            (int) config('atutu.business_accounts.broadcast_dispatch_batch', 25),
        );

        $this->info('Sent '.$result['sent'].' scheduled broadcast(s); '.$result['failed'].' failed.');

        return self::SUCCESS;
    }
}
