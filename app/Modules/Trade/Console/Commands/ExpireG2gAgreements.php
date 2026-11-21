<?php

namespace App\Modules\Trade\Console\Commands;

use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Services\G2gAgreementService;
use Illuminate\Console\Command;

class ExpireG2gAgreements extends Command
{
    protected $signature = 'trade:expire-agreements {--json : Output the result as JSON}';

    protected $description = 'Expire active G2G agreements whose end date has passed.';

    public function handle(G2gAgreementService $agreements): int
    {
        $expired = 0;

        TradeG2gAgreement::query()
            ->where('status', TradeG2gAgreement::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->chunkById(100, function ($batch) use ($agreements, &$expired): void {
                foreach ($batch as $agreement) {
                    if ($agreements->expire($agreement)) {
                        $expired++;
                    }
                }
            });

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => true, 'expired' => $expired]));
        } else {
            $this->info('Expired '.$expired.' agreement(s).');
        }

        return self::SUCCESS;
    }
}
