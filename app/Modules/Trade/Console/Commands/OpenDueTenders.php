<?php

namespace App\Modules\Trade\Console\Commands;

use App\Modules\Trade\Services\TenderService;
use Illuminate\Console\Command;

class OpenDueTenders extends Command
{
    protected $signature = 'trade:open-tenders {--json : Output the result as JSON}';

    protected $description = 'Open bids for trade tenders whose scheduled opening time has arrived.';

    public function handle(TenderService $tenders): int
    {
        $opened = $tenders->openDue();

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => true, 'opened' => $opened]));
        } else {
            $this->info('Opened '.$opened.' tender(s).');
        }

        return self::SUCCESS;
    }
}
