<?php

namespace App\Modules\Shared\Uploads;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Uploads\Jobs\ScanUploadedFile;
use App\Modules\Shared\Uploads\Models\MediaScan;
use App\Modules\Shared\Uploads\Scanning\MalwareScanner;
use App\Modules\Shared\Uploads\Scanning\ScanResult;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Central malware-scan pipeline for stored media (TD-31). Upload sites record
 * a pending scan atomically with the stored file; a queued job (or the
 * media:scan-pending relay) runs the scanner and quarantines infected files.
 * Disabled by default, so existing upload behaviour is unchanged until an
 * operator opts in and configures a scanner engine.
 */
class MediaScanService
{
    public function __construct(
        private readonly MalwareScanner $scanner,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.uploads.scan.enabled', false);
    }

    /**
     * Record a pending scan and dispatch the worker. Idempotent per disk+path:
     * a file already scanned is not re-queued.
     */
    public function queueScan(string $disk, string $path): ?MediaScan
    {
        if (! $this->enabled() || trim($path) === '') {
            return null;
        }

        $scan = MediaScan::query()->firstOrCreate(
            ['disk' => $disk, 'path' => $path],
            ['status' => MediaScan::STATUS_PENDING, 'scanner' => $this->scanner->name()],
        );

        if ($scan->status === MediaScan::STATUS_PENDING) {
            ScanUploadedFile::dispatch($scan->id);
        }

        return $scan;
    }

    public function scanNow(MediaScan|int $scan): MediaScan
    {
        $scan = $scan instanceof MediaScan ? $scan : MediaScan::query()->findOrFail($scan);

        if (! $this->enabled()) {
            $scan->forceFill([
                'status' => MediaScan::STATUS_SKIPPED,
                'scanned_at' => now(),
            ])->save();

            return $scan;
        }

        $filesystem = Storage::disk($scan->disk);

        if (! $filesystem->exists($scan->path)) {
            $scan->forceFill([
                'status' => MediaScan::STATUS_ERROR,
                'scanner' => $this->scanner->name(),
                'scanned_at' => now(),
            ])->save();

            return $scan;
        }

        $result = $this->scanner->scan($filesystem->path($scan->path));

        $scan->forceFill([
            'status' => $result->status,
            'signature' => $result->signature,
            'scanner' => $this->scanner->name(),
            'size' => $filesystem->size($scan->path),
            'scanned_at' => now(),
        ])->save();

        if ($result->isInfected()) {
            $this->quarantine($scan, $filesystem, $result);
        }

        return $scan;
    }

    private function quarantine(MediaScan $scan, Filesystem $filesystem, ScanResult $result): void
    {
        if ((bool) config('atutu.uploads.scan.quarantine', true)) {
            try {
                $filesystem->delete($scan->path);
            } catch (\Throwable $exception) {
                Log::warning('Could not quarantine infected upload.', [
                    'disk' => $scan->disk,
                    'path' => $scan->path,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        Log::warning('Infected upload detected.', [
            'disk' => $scan->disk,
            'path' => $scan->path,
            'signature' => $result->signature,
        ]);

        $this->audit->log('media.infected', null, $scan, [
            'disk' => $scan->disk,
            'path' => $scan->path,
            'signature' => $result->signature,
        ]);

        $this->notifications->notifyAdmins(
            'media.infected',
            'Infected upload blocked',
            'An uploaded file matched '.$result->signature.' and was quarantined.',
            ['disk' => $scan->disk, 'path' => $scan->path, 'signature' => $result->signature],
        );
    }
}
