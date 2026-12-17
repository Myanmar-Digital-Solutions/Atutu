<?php

namespace App\Modules\Integrations\Sms;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Shared\Support\RetryLoop;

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
        RetryLoop::run(
            fn () => $this->inner->send($phone, $message),
            $this->attempts,
            $this->backoffMs,
        );
    }
}
