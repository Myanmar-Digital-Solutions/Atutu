<?php

namespace App\Modules\Shared\Uploads\Jobs;

use App\Modules\Shared\Uploads\MediaScanService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ScanUploadedFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(public int $scanId) {}

    public function handle(MediaScanService $scans): void
    {
        $scans->scanNow($this->scanId);
    }
}
