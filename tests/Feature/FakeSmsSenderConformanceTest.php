<?php

namespace Tests\Feature;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use Tests\Support\Conformance\SmsSenderConformance;
use Tests\Support\FakeSmsSender;

class FakeSmsSenderConformanceTest extends SmsSenderConformance
{
    private FakeSmsSender $fake;

    protected function sender(): SmsSender
    {
        return $this->fake;
    }

    protected function arrangeSuccess(): void
    {
        $this->fake = new FakeSmsSender;
    }

    protected function arrangeFailure(): void {}

    protected function assertDelivered(string $phone, string $message): void
    {
        $this->assertSame([['phone' => $phone, 'message' => $message]], $this->fake->sent);
    }

    protected function canSimulateFailure(): bool
    {
        return false;
    }
}
