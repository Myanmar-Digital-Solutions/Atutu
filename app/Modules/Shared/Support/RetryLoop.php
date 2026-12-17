<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use RuntimeException;

/**
 * The bounded retry loop behind the integration decorators, so a backoff change
 * is made once rather than copied per contract.
 */
final class RetryLoop
{
    /**
     * @param  class-string<\Throwable>  $retryOnly
     */
    public static function run(callable $operation, int $attempts, int $backoffMs, string $retryOnly = RuntimeException::class): mixed
    {
        $tries = max(1, $attempts);

        for ($attempt = 1; ; $attempt++) {
            try {
                return $operation();
            } catch (\Throwable $exception) {
                if ($attempt >= $tries || ! $exception instanceof $retryOnly) {
                    throw $exception;
                }

                if ($backoffMs > 0) {
                    usleep($backoffMs * 1000 * $attempt);
                }
            }
        }
    }
}
