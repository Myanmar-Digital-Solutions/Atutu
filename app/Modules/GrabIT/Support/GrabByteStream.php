<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Support;

use App\Modules\GrabIT\Contracts\ByteStream;

/**
 * `GrabHttp` behind the name the engine depends on. No policy lives here: the
 * guard, the redirect re-check and the caps are all inside `GrabHttp` already.
 */
final class GrabByteStream implements ByteStream
{
    public function __construct(
        private readonly GrabHttp $http,
    ) {}

    public function fetch(
        string $url,
        array $headers,
        callable $onHead,
        callable $onBody,
        int $timeoutSeconds = 0,
    ): array {
        return $this->http->stream($url, $headers, $onHead, $onBody, $timeoutSeconds);
    }

    public function peek(string $url, array $headers = []): array
    {
        return $this->http->page($url, $headers);
    }
}
