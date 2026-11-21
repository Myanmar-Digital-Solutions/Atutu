<?php

namespace App\Modules\Integrations\Sms\Drivers;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TwilioSmsSender implements SmsSender
{
    public function __construct(
        private readonly ?string $accountSid,
        private readonly ?string $authToken,
        private readonly ?string $from,
    ) {}

    public function send(string $phone, string $message): void
    {
        if ($this->accountSid === null || $this->authToken === null || $this->from === null) {
            throw new RuntimeException('Twilio credentials are not configured.');
        }

        $response = Http::withBasicAuth($this->accountSid, $this->authToken)
            ->asForm()
            ->timeout(10)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$this->accountSid}/Messages.json", [
                'From' => $this->from,
                'To' => $phone,
                'Body' => $message,
            ]);

        if ($response->failed()) {
            Log::warning('Twilio SMS failed.', [
                'status' => $response->status(),
                'code' => $response->json('code'),
            ]);

            throw new RuntimeException('SMS delivery failed.');
        }
    }
}
