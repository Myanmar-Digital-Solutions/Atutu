<?php

namespace App\Modules\Cloud\Console\Commands;

use App\Modules\Cloud\Services\CloudQuotaService;
use Illuminate\Console\Command;

class ExpireCloudStorage extends Command
{
    protected $signature = 'cloud:expire';

    protected $description = 'Close storage windows whose paid period and grace have ended, then apply the over-allowance policy';

    public function handle(CloudQuotaService $quota): int
    {
        $result = $quota->expireAndEnforce();

        $this->info('Expired '.$result['expired'].' purchase(s); enforced '.$result['enforced'].' member(s), purged '.$result['trimmed'].' file(s).');

        return self::SUCCESS;
    }
}
