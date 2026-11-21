<?php

namespace App\Modules\Shared\Uploads\Scanning;

/**
 * No-op scanner used for dev and tests (and as the safe default until an
 * operator wires up a real engine). It never blocks an upload.
 */
class NullScanner implements MalwareScanner
{
    public function scan(string $absolutePath): ScanResult
    {
        return ScanResult::clean();
    }

    public function name(): string
    {
        return 'null';
    }
}
