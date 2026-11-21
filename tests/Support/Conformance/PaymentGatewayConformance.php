<?php

namespace Tests\Support\Conformance;

use App\Modules\Payments\Contracts\PaymentGateway;
use Tests\TestCase;

/**
 * Shared contract every PaymentGateway adapter must satisfy. Concrete adapters
 * extend this case and supply a driver; the assertions here are the minimum
 * guarantees the rest of the platform relies on (tokenisation without raw PAN,
 * well-formed charge/refund results, a reference on success).
 */
abstract class PaymentGatewayConformance extends TestCase
{
    abstract protected function gateway(): PaymentGateway;

    /**
     * Adapters that talk to a network fake it here. The mock needs nothing.
     */
    protected function arrangeProvider(): void
    {
        //
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->arrangeProvider();
    }

    public function test_name_is_a_non_empty_string(): void
    {
        $name = $this->gateway()->name();

        $this->assertNotSame('', $name);
        $this->assertSame(strtolower($name), $name, 'Gateway names are lowercase slugs.');
    }

    public function test_tokenize_card_returns_a_reusable_token_and_never_the_raw_pan(): void
    {
        $result = $this->gateway()->tokenize([
            'type' => 'card',
            'card_number' => '4242 4242 4242 4242',
            'exp_month' => 12,
            'exp_year' => 2030,
        ]);

        $this->assertArrayHasKey('token', $result);
        $this->assertArrayHasKey('brand', $result);
        $this->assertArrayHasKey('last4', $result);
        $this->assertArrayHasKey('exp_month', $result);
        $this->assertArrayHasKey('exp_year', $result);
        $this->assertIsString($result['token']);
        $this->assertNotSame('', $result['token']);
        $this->assertSame('4242', $result['last4']);
        $this->assertStringNotContainsString('4242424242424242', $result['token']);
    }

    public function test_tokenize_mobile_wallet_and_bank_return_the_same_shape(): void
    {
        foreach ([
            ['type' => 'mobile_wallet', 'wallet_phone' => '09791000123', 'provider' => 'KBZPay'],
            ['type' => 'bank', 'account_number' => '000111222333'],
        ] as $payload) {
            $result = $this->gateway()->tokenize($payload);

            $this->assertArrayHasKey('token', $result);
            $this->assertIsString($result['token']);
            $this->assertNotSame('', $result['token']);
        }
    }

    public function test_charge_returns_a_well_formed_result(): void
    {
        $result = $this->gateway()->charge($this->chargeIntent());

        $this->assertArrayHasKey('status', $result);
        $this->assertArrayHasKey('reference', $result);
        $this->assertArrayHasKey('message', $result);
        $this->assertContains($result['status'], ['succeeded', 'failed', 'pending']);
    }

    public function test_a_successful_charge_carries_a_reference(): void
    {
        $result = $this->gateway()->charge($this->chargeIntent());

        if ($result['status'] !== 'succeeded') {
            $this->markTestSkipped('Adapter did not settle the charge in this environment.');
        }

        $this->assertIsString($result['reference']);
        $this->assertNotSame('', $result['reference']);
    }

    public function test_refund_returns_a_well_formed_result(): void
    {
        $charge = $this->gateway()->charge($this->chargeIntent());

        if (($charge['status'] ?? null) !== 'succeeded' || blank($charge['reference'] ?? null)) {
            $this->markTestSkipped('Adapter has no settled charge to refund in this environment.');
        }

        $result = $this->gateway()->refund((string) $charge['reference'], 1000, ['reason' => 'conformance']);

        $this->assertArrayHasKey('status', $result);
        $this->assertArrayHasKey('reference', $result);
        $this->assertArrayHasKey('message', $result);
        $this->assertContains($result['status'], ['succeeded', 'failed', 'pending']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function chargeIntent(): array
    {
        return [
            'amount' => 5000,
            'currency' => 'ATT',
            'token' => 'conformance-token',
            'description' => 'Conformance charge',
            'metadata' => [],
        ];
    }
}