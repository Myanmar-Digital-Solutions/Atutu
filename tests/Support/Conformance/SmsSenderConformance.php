<?php

namespace Tests\Support\Conformance;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use RuntimeException;
use Tests\TestCase;

/**
 * Shared contract every SmsSender adapter must satisfy: a send delivers the
 * exact phone and message, and a provider failure is surfaced as an exception
 * rather than swallowed. Concrete adapters supply the sender, a faked transport
 * and an observation hook; drivers that cannot fail skip the failure case.
 */
abstract class SmsSenderConformance extends TestCase
{
    abstract protected function sender(): SmsSender;

    abstract protected function arrangeSuccess(): void;

    abstract protected function arrangeFailure(): void;

    abstract protected function assertDelivered(string $phone, string $message): void;

    abstract protected function canSimulateFailure(): bool;

    public function test_send_delivers_the_phone_and_message(): void
    {
        $this->arrangeSuccess();

        $phone = '959777000123';
        $message = 'Your Atutu code is 123456.';

        $this->sender()->send($phone, $message);

        $this->assertDelivered($phone, $message);
    }

    public function test_send_surfaces_a_delivery_failure(): void
    {
        if (! $this->canSimulateFailure()) {
            $this->markTestSkipped('This driver has no failing transport to simulate.');
        }

        $this->arrangeFailure();

        $this->expectException(RuntimeException::class);

        $this->sender()->send('959777000123', 'Your Atutu code is 123456.');
    }
}
