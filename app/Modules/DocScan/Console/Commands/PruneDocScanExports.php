<?php

namespace App\Modules\DocScan\Console\Commands;

use App\Modules\DocScan\Support\DocScanExportService;
use Illuminate\Console\Command;

/**
 * Retention for the scanner's finished files.
 *
 * An export stops being readable the minute its `expires_at` passes, so every byte after
 * that is a scanned passport the API will no longer hand to anyone. This lifts those off
 * the disk and retires the row; the copy a member saved into the cloud locker is separate
 * bytes on another disk and survives, which is the point of saving it.
 */
class PruneDocScanExports extends Command
{
    protected $signature = 'docscan:prune-exports {--days= : Retention window for rows that never expired}';

    protected $description = 'Delete scanner exports whose link died or whose retention window closed';

    public function handle(DocScanExportService $exports): int
    {
        $days = $this->option('days');
        $removed = $exports->prune($days === null ? null : max(1, (int) $days));

        $this->info("Removed {$removed} export(s) past their lifetime.");

        return self::SUCCESS;
    }
}
