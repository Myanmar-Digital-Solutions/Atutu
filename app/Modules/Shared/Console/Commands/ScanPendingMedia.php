<?php

namespace App\Modules\Shared\Console\Commands;

use App\Modules\Shared\Uploads\MediaScanService;
use App\Modules\Shared\Uploads\Models\MediaScan;
use Illuminate\Console\Command;

class ScanPendingMedia extends Command
{
    protected $signature = 'media:scan-pending {--limit=50 : Maximum number of scans to process}';

    protected $description = 'Scan pending or errored media uploads (recovery if the queue stopped before scanning)';

    public function handle(MediaScanService $scans): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $rows = MediaScan::query()
            ->whereIn('status', [MediaScan::STATUS_PENDING, MediaScan::STATUS_ERROR])
            ->oldest('id')
            ->limit($limit)
            ->get();

        $clean = 0;
        $infected = 0;

        foreach ($rows as $row) {
            $result = $scans->scanNow($row);

            if ($result->isInfected()) {
                $infected++;
            } elseif ($result->status === MediaScan::STATUS_CLEAN) {
                $clean++;
            }
        }

        $this->info(sprintf(
            'Scanned %d uploads: %d clean, %d infected.',
            $rows->count(),
            $clean,
            $infected,
        ));

        return self::SUCCESS;
    }
}
