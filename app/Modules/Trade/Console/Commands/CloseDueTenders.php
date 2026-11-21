<?php

namespace App\Modules\Trade\Console\Commands;

use App\Modules\Trade\Services\TenderService;
use Illuminate\Console\Command;

class CloseDueTenders extends Command
{
    protected $signature = 'trade:close-tenders {--json : Output the result as JSON}';

    protected $description = 'Close published trade tenders whose submission deadline has passed.';

    public function handle(TenderService $tenders): int
    {
        $closed = $tenders->closeDue();

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => true, 'closed' => $closed]));
        } else {
            $this->info('Closed '.$closed.' tender(s).');
        }

        return self::SUCCESS;
    }
}
