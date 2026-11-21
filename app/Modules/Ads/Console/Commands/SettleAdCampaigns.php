<?php

namespace App\Modules\Ads\Console\Commands;

use App\Modules\Ads\Services\AdService;
use Illuminate\Console\Command;

class SettleAdCampaigns extends Command
{
    protected $signature = 'ads:settle';

    protected $description = 'Complete ended or budget-exhausted ad campaigns and refund unused budget';

    public function handle(AdService $ads): int
    {
        $count = $ads->settleAll();

        $this->info("Settled {$count} ad campaign(s).");

        return self::SUCCESS;
    }
}
