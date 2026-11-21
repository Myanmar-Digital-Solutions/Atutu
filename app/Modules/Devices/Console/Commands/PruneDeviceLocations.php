<?php

namespace App\Modules\Devices\Console\Commands;

use App\Modules\Devices\Models\DeviceLocation;
use Illuminate\Console\Command;

class PruneDeviceLocations extends Command
{
    protected $signature = 'devices:prune-locations';

    protected $description = 'Delete location pings older than the configured retention window';

    public function handle(): int
    {
        $days = max(1, (int) config('atutu.devices.location_retention_days', 90));
        $cutoff = now()->subDays($days);

        $deleted = DeviceLocation::query()
            ->where('captured_at', '<', $cutoff)
            ->delete();

        $this->info("Pruned {$deleted} location pings older than {$days} days.");

        return self::SUCCESS;
    }
}
