<?php

namespace App\Modules\Security\Console\Commands;

use App\Modules\Security\Support\BlindIndexGuard;
use Illuminate\Console\Command;

class CheckBlindIndexKey extends Command
{
    protected $signature = 'identity:check-key';

    protected $description = 'Verify the configured PII blind-index key still matches the stored indexes';

    public function handle(): int
    {
        $problem = BlindIndexGuard::problem();

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $this->info('Blind index key matches the stored indexes.');

        return self::SUCCESS;
    }
}
