<?php

namespace Tests\Feature;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Integrations\Sms\Drivers\TwilioSmsSender;
use Illuminate\Support\Facades\Http;
use Tests\Support\Conformance\SmsSenderConformance;

class TwilioSmsSenderConformanceTest extends SmsSenderConformance
{
    private const SID = 'ACtestsid';

    private const TOKEN = 'test-token';

    private const FROM = '+15005550006';

    protected function sender(): SmsSender
    {
        return new TwilioSmsSender(self::SID, self::TOKEN, self::FROM);
    }

    protected function arrangeSuccess(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SM1', 'status' => 'queued'], 201),
        ]);
    }

    protected function arrangeFailure(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['code' => 20003, 'message' => 'Authenticate'], 401),
        ]);
    }

    protected function assertDelivered(string $phone, string $message): void
    {
        Http::assertSent(fn ($request) => $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/'.self::SID.'/Messages.json'
            && $request['To'] === $phone
            && $request['Body'] === $message
            && $request['From'] === self::FROM);
    }

    protected function canSimulateFailure(): bool
    {
        return true;
    }
}
