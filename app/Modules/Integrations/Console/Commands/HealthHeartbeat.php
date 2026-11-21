<?php

namespace App\Modules\Integrations\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class HealthHeartbeat extends Command
{
    protected $signature = 'health:heartbeat';

    protected $description = 'Record scheduler liveness for the /api/health readiness check';

    public function handle(): int
    {
        Cache::put('atutu.health.scheduler', now()->getTimestamp(), 300);

        return self::SUCCESS;
    }
}
