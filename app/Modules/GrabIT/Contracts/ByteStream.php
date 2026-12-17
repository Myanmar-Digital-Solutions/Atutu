<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Contracts;

/*
 * The only thing the pump needs from the network.
 *
 * `GrabHttp` is final and opens a real socket, so a test of the pump would either
 * pull a file off the internet or skip the one part worth checking. The engine
 * asks for this interface instead and the container answers with the curl-backed
 * implementation, which means the resume, cap, retry and finish paths are all
 * testable without a host to call.
 */
interface ByteStream
{
    /**
     * Move bytes to `$onBody` until the head says stop, the budget runs out, or
     * the document ends. `$onHead` runs once the headers are complete and before
     * any body byte arrives, which is the last moment a caller can refuse them.
     *
     * @param  array<string, string>  $headers
     * @param  callable(int, array<string, list<string>>, string): void  $onHead
     * @param  callable(string): bool  $onBody
     * @return array{status: int, bytes: int, final: string, headers: array<string, list<string>>, aborted: bool}
     */
    public function fetch(
        string $url,
        array $headers,
        callable $onHead,
        callable $onBody,
        int $timeoutSeconds = 0,
    ): array;

    /**
     * Read one small document — a thumbnail — into memory.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, type: string, final: string}
     */
    public function peek(string $url, array $headers = []): array;
}
