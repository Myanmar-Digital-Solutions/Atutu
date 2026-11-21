<?php

namespace App\Modules\LostFound\Console\Commands;

use App\Modules\LostFound\Services\LostFoundService;
use Illuminate\Console\Command;

class ExpireLostFound extends Command
{
    protected $signature = 'lost-found:expire';

    protected $description = 'Expire lost and found handovers and posts, refunding held rewards';

    public function handle(LostFoundService $lostFound): int
    {
        $expired = $lostFound->expireDue();

        $this->info(sprintf('Expired %d lost and found record(s).', $expired));

        return self::SUCCESS;
    }
}
