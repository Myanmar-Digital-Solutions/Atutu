<?php

namespace App\Modules\Shared\Uploads\Scanning;

class UploadScanManager implements MalwareScanner
{
    public function __construct(private readonly string $driver) {}

    public function scan(string $absolutePath): ScanResult
    {
        return $this->scanner()->scan($absolutePath);
    }

    public function name(): string
    {
        return $this->driver;
    }

    public function driverName(): string
    {
        return $this->driver;
    }

    private function scanner(): MalwareScanner
    {
        return match ($this->driver) {
            'clamav' => new ClamAvScanner(
                (string) config('atutu.uploads.clamav.host', '127.0.0.1'),
                (int) config('atutu.uploads.clamav.port', 3310),
                config('atutu.uploads.clamav.socket'),
                (int) config('atutu.uploads.clamav.timeout', 10),
            ),
            default => new NullScanner,
        };
    }
}
