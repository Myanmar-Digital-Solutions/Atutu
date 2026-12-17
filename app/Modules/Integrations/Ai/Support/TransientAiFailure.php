<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Ai\Support;

use RuntimeException;

/**
 * A provider failure another request can plausibly clear: rate limiting, a
 * timeout, or the provider's own 5xx. Anything else is a permanent refusal, so
 * resolve() returns a plain RuntimeException that the retry decorator lets
 * through on the first pass rather than paying for it three times.
 */
final class TransientAiFailure extends RuntimeException
{
    /** @var list<int> */
    private const RETRYABLE_STATUS = [408, 409, 425, 429];

    public static function resolve(int $status, string $message): RuntimeException
    {
        return $status >= 500 || in_array($status, self::RETRYABLE_STATUS, true)
            ? new self($message)
            : new RuntimeException($message);
    }
}
