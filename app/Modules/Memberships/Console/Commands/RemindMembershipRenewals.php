<?php

namespace App\Modules\Memberships\Console\Commands;

use App\Modules\Memberships\Services\MembershipService;
use Illuminate\Console\Command;

class RemindMembershipRenewals extends Command
{
    protected $signature = 'memberships:remind';

    protected $description = 'Send staged expiry reminders for membership subscriptions';

    public function handle(MembershipService $memberships): int
    {
        $count = $memberships->sendExpiryReminders();

        $this->info('Sent '.$count.' membership reminder(s).');

        return self::SUCCESS;
    }
}
