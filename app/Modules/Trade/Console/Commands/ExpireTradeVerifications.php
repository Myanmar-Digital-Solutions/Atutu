<?php

namespace App\Modules\Trade\Console\Commands;

use App\Modules\Trade\Services\VerificationService;
use Illuminate\Console\Command;

class ExpireTradeVerifications extends Command
{
    protected $signature = 'trade:expire-verifications {--json : Output the result as JSON}';

    protected $description = 'Remind organizations of expiring trade verifications and expire lapsed ones.';

    public function handle(VerificationService $verifications): int
    {
        $result = $verifications->sweep();

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => true] + $result));
        } else {
            $this->info('Reminded '.$result['reminded'].' and expired '.$result['expired'].' verification(s).');
        }

        return self::SUCCESS;
    }
}
