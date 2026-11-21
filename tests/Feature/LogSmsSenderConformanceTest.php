<?php

namespace Tests\Feature;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Integrations\Sms\Drivers\LogSmsSender;
use Illuminate\Support\Facades\Log;
use Tests\Support\Conformance\SmsSenderConformance;

class LogSmsSenderConformanceTest extends SmsSenderConformance
{
    protected function sender(): SmsSender
    {
        return new LogSmsSender;
    }

    protected function arrangeSuccess(): void
    {
        Log::spy();
    }

    protected function arrangeFailure(): void {}

    protected function assertDelivered(string $phone, string $message): void
    {
        // The log driver masks PII, so delivery is proven by the masked entry
        // carrying the message length rather than the raw phone or body.
        Log::shouldHaveReceived('info')->once()->withArgs(
            fn (string $msg, array $ctx) => $msg === 'SMS dispatched (log driver).'
                && ($ctx['length'] ?? null) === strlen($message),
        );
    }

    protected function canSimulateFailure(): bool
    {
        return false;
    }
}
