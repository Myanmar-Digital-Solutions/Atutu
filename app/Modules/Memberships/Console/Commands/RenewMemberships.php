<?php

namespace App\Modules\Memberships\Console\Commands;

use App\Modules\Memberships\Services\MembershipService;
use Illuminate\Console\Command;

class RenewMemberships extends Command
{
    protected $signature = 'memberships:renew';

    protected $description = 'Renew membership subscriptions that are due and funded';

    public function handle(MembershipService $memberships): int
    {
        $result = $memberships->renewDueSubscriptions();

        $this->info('Renewed '.$result['renewed'].' membership(s); '.$result['failed'].' failed.');

        return self::SUCCESS;
    }
}
