<?php

namespace App\Modules\Cloud\Console\Commands;

use App\Modules\Cloud\Services\CloudQuotaService;
use Illuminate\Console\Command;

class RenewCloudStorage extends Command
{
    protected $signature = 'cloud:renew';

    protected $description = 'Renew cloud storage windows that fall due and are funded';

    public function handle(CloudQuotaService $quota): int
    {
        $result = $quota->renewDue();

        $this->info('Renewed '.$result['renewed'].' storage purchase(s), failed '.$result['failed'].'.');

        return self::SUCCESS;
    }
}
