<?php

namespace App\Modules\Integrations\Sms;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use RuntimeException;

/**
 * Wraps an SmsSender and retries a failed delivery a bounded number of times
 * with linear backoff before giving up. A driver that never throws (log, fake)
 * passes straight through; only a genuine provider failure triggers a retry.
 */
class RetryingSmsSender implements SmsSender
{
    public function __construct(
        private readonly SmsSender $inner,
        private readonly int $attempts = 3,
        private readonly int $backoffMs = 100,
    ) {}

    public function send(string $phone, string $message): void
    {
        $tries = max(1, $this->attempts);

        for ($attempt = 1; ; $attempt++) {
            try {
                $this->inner->send($phone, $message);

                return;
            } catch (RuntimeException $exception) {
                if ($attempt >= $tries) {
                    throw $exception;
                }

                if ($this->backoffMs > 0) {
                    usleep($this->backoffMs * 1000 * $attempt);
                }
            }
        }
    }
}
