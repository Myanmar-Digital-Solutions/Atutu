<?php

namespace App\Modules\Mate\Console\Commands;

use App\Modules\Mate\Support\MateVoice;
use Illuminate\Console\Command;

class ExpireMateQueue extends Command
{
    protected $signature = 'mate:expire-queue';

    protected $description = 'Close Mate voice seats left waiting by an app that died, and end runs that overran their budget';

    public function handle(MateVoice $voice): int
    {
        $count = $voice->expireStale();

        $this->info("Expired {$count} Mate voice session(s).");

        return self::SUCCESS;
    }
}
