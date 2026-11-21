<?php

namespace App\Modules\Calls\Console\Commands;

use App\Modules\Calls\Services\CallExpiry;
use Illuminate\Console\Command;

class ExpireStaleCalls extends Command
{
    protected $signature = 'calls:expire-stale';

    protected $description = 'End calls that have been ringing past the configured timeout';

    public function handle(CallExpiry $expiry): int
    {
        $count = $expiry->expireStale();

        $this->info("Expired {$count} stale call(s).");

        return self::SUCCESS;
    }
}
