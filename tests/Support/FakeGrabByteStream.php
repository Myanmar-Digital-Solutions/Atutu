<?php

namespace Tests\Support;

use App\Modules\GrabIT\Contracts\ByteStream;

/**
 * A file server that answers from memory.
 *
 * Everything worth testing about the pump happens after the first line of an
 * answer — where a chunk is written, when a pass stops, what a resume asks for —
 * and none of that can be entrusted to a real CDN in a test run. This hands out one
 * byte string, keeps the part it was asked for, and stops feeding the moment the
 * caller says it has had enough, which is the contract the curl-backed stream keeps.
 */
class FakeGrabByteStream implements ByteStream
{
    public int $fetches = 0;

    /** @var list<string> */
    public array $rangesAsked = [];

    public function __construct(
        public string $payload = '',
        public int $status = 200,
        public string $contentType = 'application/pdf',
        public bool $honoursRange = true,
        public int $chunkBytes = 65536,
    ) {}

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, bytes: int, final: string, headers: array<string, list<string>>, aborted: bool}
     */
    public function fetch(string $url, array $headers, callable $onHead, callable $onBody, int $timeoutSeconds = 0): array
    {
        $this->fetches++;
        $this->rangesAsked[] = (string) ($headers['Range'] ?? '');

        $size = strlen($this->payload);
        $from = 0;
        $to = max(0, $size - 1);
        $partial = $this->honoursRange && isset($headers['Range']);

        if ($partial && preg_match('#bytes=(\d+)-(\d*)#', (string) $headers['Range'], $matches) === 1) {
            $from = min($to, (int) $matches[1]);
            $to = $matches[2] === '' ? $to : min($to, (int) $matches[2]);
        }

        if ($this->status >= 400) {
            $onHead($this->status, ['content-type' => ['text/plain']], $url);

            return ['status' => $this->status, 'bytes' => 0, 'final' => $url, 'headers' => [], 'aborted' => false];
        }

        $body = $partial ? substr($this->payload, $from, $to - $from + 1) : $this->payload;
        $status = $partial ? 206 : 200;
        $sent = ['content-type' => [$this->contentType], 'content-length' => [(string) strlen($body)]];

        if ($partial) {
            $sent['content-range'] = ["bytes {$from}-{$to}/{$size}"];
        }

        $onHead($status, $sent, $url);

        $moved = 0;
        $aborted = false;

        foreach (str_split($body, max(1, $this->chunkBytes)) as $chunk) {
            if (! $onBody($chunk)) {
                $aborted = true;

                break;
            }

            $moved += strlen($chunk);
        }

        return ['status' => $status, 'bytes' => $moved, 'final' => $url, 'headers' => $sent, 'aborted' => $aborted];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, type: string, final: string}
     */
    public function peek(string $url, array $headers = []): array
    {
        return ['status' => $this->status, 'body' => $this->payload, 'type' => $this->contentType, 'final' => $url];
    }
}
