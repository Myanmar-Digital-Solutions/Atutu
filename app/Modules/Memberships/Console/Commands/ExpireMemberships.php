<?php

namespace App\Modules\Memberships\Console\Commands;

use App\Modules\Memberships\Services\MembershipService;
use Illuminate\Console\Command;

class ExpireMemberships extends Command
{
    protected $signature = 'memberships:expire';

    protected $description = 'Mark membership subscriptions whose paid period has ended as expired';

    public function handle(MembershipService $memberships): int
    {
        $count = $memberships->expireOverdue();

        $this->info("Expired {$count} membership subscription(s).");

        return self::SUCCESS;
    }
}
