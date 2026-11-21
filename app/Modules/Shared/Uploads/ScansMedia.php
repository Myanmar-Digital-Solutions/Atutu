<?php

namespace App\Modules\Shared\Uploads;

/**
 * Lets a storage helper queue a malware scan for a file it just persisted.
 * The config guard runs before the service is resolved, so the disabled
 * default adds no overhead and changes no behaviour.
 */
trait ScansMedia
{
    protected function queueMediaScan(string $disk, string $path): void
    {
        if (! (bool) config('atutu.uploads.scan.enabled', false)) {
            return;
        }

        app(MediaScanService::class)->queueScan($disk, $path);
    }
}
