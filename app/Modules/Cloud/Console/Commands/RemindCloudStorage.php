<?php

namespace App\Modules\Cloud\Console\Commands;

use App\Modules\Cloud\Services\CloudQuotaService;
use Illuminate\Console\Command;

class RemindCloudStorage extends Command
{
    protected $signature = 'cloud:remind';

    protected $description = 'Send staged expiry reminders for storage purchases that are about to end';

    public function handle(CloudQuotaService $quota): int
    {
        $count = $quota->sendReminders();

        $this->info('Sent '.$count.' storage expiry reminder(s).');

        return self::SUCCESS;
    }
}
