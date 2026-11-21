<?php

namespace App\Modules\Integrations\Sms;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Integrations\Sms\Drivers\LogSmsSender;
use App\Modules\Integrations\Sms\Drivers\TwilioSmsSender;

class SmsManager implements SmsSender
{
    public function __construct(private readonly string $driver) {}

    public function send(string $phone, string $message): void
    {
        $this->sender()->send($phone, $message);
    }

    public function driverName(): string
    {
        return $this->driver;
    }

    private function sender(): SmsSender
    {
        $sender = match ($this->driver) {
            'twilio' => new TwilioSmsSender(
                config('services.sms.twilio.sid'),
                config('services.sms.twilio.token'),
                config('services.sms.twilio.from'),
            ),
            default => new LogSmsSender,
        };

        $attempts = (int) config('services.sms.retry_attempts', 3);

        return $attempts > 1
            ? new RetryingSmsSender($sender, $attempts, (int) config('services.sms.retry_backoff_ms', 100))
            : $sender;
    }
}
