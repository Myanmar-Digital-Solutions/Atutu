<?php

namespace App\Modules\Shared\Uploads\Scanning;

/**
 * Scans files through a running clamd daemon using the INSTREAM protocol, so
 * no clamdscan binary is required. Connects over a Unix socket when one is
 * configured, otherwise TCP. A connection or protocol failure returns an error
 * verdict (never a silent "clean") so the caller can retry or quarantine.
 */
class ClamAvScanner implements MalwareScanner
{
    private const CHUNK_SIZE = 65536;

    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 3310,
        private readonly ?string $socket = null,
        private readonly int $timeout = 10,
    ) {}

    public function name(): string
    {
        return 'clamav';
    }

    public function scan(string $absolutePath): ScanResult
    {
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return ScanResult::error('File is not readable.');
        }

        $useSocket = $this->socket !== null && $this->socket !== '';
        $address = $useSocket ? 'unix://'.$this->socket : 'tcp://'.$this->host.':'.$this->port;

        $errno = 0;
        $errstr = '';
        $connection = @fsockopen($address, $useSocket ? -1 : $this->port, $errno, $errstr, $this->timeout);

        if ($connection === false) {
            return ScanResult::error('ClamAV connection failed: '.$errstr);
        }

        stream_set_timeout($connection, $this->timeout);

        try {
            $response = $this->stream($connection, $absolutePath);
        } catch (\Throwable $exception) {
            return ScanResult::error('ClamAV scan failed: '.$exception->getMessage());
        } finally {
            fclose($connection);
        }

        $response = trim($response, "\0 \t\n\r");

        if (str_contains($response, 'FOUND')) {
            $signature = trim(str_replace(['stream:', 'FOUND'], '', $response));

            return ScanResult::infected($signature !== '' ? $signature : 'unknown', $response);
        }

        if (str_contains($response, 'OK')) {
            return ScanResult::clean();
        }

        return ScanResult::error('Unexpected ClamAV response: '.$response);
    }

    /**
     * @param  resource  $connection
     */
    private function stream($connection, string $absolutePath): string
    {
        fwrite($connection, "zINSTREAM\0");

        $handle = fopen($absolutePath, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('Cannot open file for scanning.');
        }

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, self::CHUNK_SIZE);

                if ($chunk === false || $chunk === '') {
                    break;
                }

                fwrite($connection, pack('N', strlen($chunk)).$chunk);
            }
        } finally {
            fclose($handle);
        }

        // A zero-length chunk terminates the stream.
        fwrite($connection, pack('N', 0));

        $response = '';

        while (! feof($connection)) {
            $part = fread($connection, 1024);

            if ($part === false || $part === '') {
                break;
            }

            $response .= $part;
        }

        return $response;
    }
}
