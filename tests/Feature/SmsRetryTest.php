<?php

namespace Tests\Feature;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Integrations\Sms\RetryingSmsSender;
use App\Modules\Integrations\Sms\SmsManager;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SmsRetryTest extends TestCase
{
    private function failingSender(int $failures): SmsSender
    {
        return new class($failures) implements SmsSender
        {
            public int $calls = 0;

            public function __construct(private int $failures) {}

            public function send(string $phone, string $message): void
            {
                $this->calls++;

                if ($this->calls <= $this->failures) {
                    throw new RuntimeException('SMS delivery failed.');
                }
            }
        };
    }

    public function test_retries_a_transient_failure_then_succeeds(): void
    {
        $inner = $this->failingSender(2);

        (new RetryingSmsSender($inner, 3, 0))->send('959777000123', 'code 123456');

        $this->assertSame(3, $inner->calls);
    }

    public function test_gives_up_after_the_attempt_budget(): void
    {
        $inner = $this->failingSender(PHP_INT_MAX);

        try {
            (new RetryingSmsSender($inner, 3, 0))->send('959777000123', 'code 123456');
            $this->fail('Expected the delivery to fail after exhausting retries.');
        } catch (RuntimeException) {
            $this->assertSame(3, $inner->calls);
        }
    }

    public function test_attempts_of_one_does_not_retry(): void
    {
        $inner = $this->failingSender(PHP_INT_MAX);

        try {
            (new RetryingSmsSender($inner, 1, 0))->send('959777000123', 'code 123456');
            $this->fail('Expected an immediate failure.');
        } catch (RuntimeException) {
            $this->assertSame(1, $inner->calls);
        }
    }

    public function test_manager_retries_a_failing_provider(): void
    {
        config([
            'services.sms.retry_attempts' => 3,
            'services.sms.retry_backoff_ms' => 0,
            'services.sms.twilio.sid' => 'ACretry',
            'services.sms.twilio.token' => 'token',
            'services.sms.twilio.from' => '+15005550006',
        ]);

        Http::fake([
            'api.twilio.com/*' => Http::sequence()
                ->push(['code' => 20429, 'message' => 'Too many requests'], 429)
                ->push(['code' => 20429, 'message' => 'Too many requests'], 429)
                ->push(['sid' => 'SM1', 'status' => 'queued'], 201),
        ]);

        (new SmsManager('twilio'))->send('959777000123', 'code 123456');

        Http::assertSentCount(3);
    }
}
