<?php

namespace Tests\Support;

use App\Modules\Integrations\Sms\Contracts\SmsSender;

class FakeSmsSender implements SmsSender
{
    /**
     * @var list<array{phone: string, message: string}>
     */
    public array $sent = [];

    public function send(string $phone, string $message): void
    {
        $this->sent[] = ['phone' => $phone, 'message' => $message];
    }

    public function lastCode(): string
    {
        $last = end($this->sent);

        preg_match('/\b(\d{6})\b/', $last['message'], $matches);

        return $matches[1];
    }
}
