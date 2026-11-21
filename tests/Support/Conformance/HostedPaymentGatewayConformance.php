<?php

namespace Tests\Support\Conformance;

use App\Modules\Payments\Contracts\HostedPaymentGateway;
use Tests\TestCase;

/**
 * Shared contract every HostedPaymentGateway adapter must satisfy: a created
 * payment yields a redirect, only a correctly signed callback verifies, success
 * is a single explicit status, and a failure always carries a human reason.
 * Concrete adapters supply configuration, a faked provider and signed fixtures.
 */
abstract class HostedPaymentGatewayConformance extends TestCase
{
    abstract protected function hostedGateway(): HostedPaymentGateway;

    abstract protected function configureProvider(): void;

    abstract protected function fakeCreateSuccess(): void;

    /**
     * @return array<string, mixed>
     */
    abstract protected function createPayload(): array;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    abstract protected function callbackPayload(array $overrides = []): array;

    /**
     * A callback whose signed fields were altered after signing, so the
     * signature no longer matches. Implementations must NOT re-sign it.
     *
     * @return array<string, mixed>
     */
    abstract protected function tamperedCallbackPayload(): array;

    abstract protected function successStatus(): string;

    abstract protected function failureStatus(): string;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureProvider();
    }

    public function test_name_is_a_non_empty_lowercase_slug(): void
    {
        $name = $this->hostedGateway()->name();

        $this->assertNotSame('', $name);
        $this->assertSame(strtolower($name), $name);
    }

    public function test_mode_is_sandbox_or_live(): void
    {
        $this->assertContains($this->hostedGateway()->mode(), ['sandbox', 'live']);
    }

    public function test_create_payment_returns_a_transaction_id_and_redirect_url(): void
    {
        $this->fakeCreateSuccess();

        $result = $this->hostedGateway()->createPayment($this->createPayload());

        $this->assertArrayHasKey('transaction_id', $result);
        $this->assertArrayHasKey('redirect_url', $result);
        $this->assertNotSame('', $result['transaction_id']);
        $this->assertStringContainsString($result['transaction_id'], $result['redirect_url']);
    }

    public function test_a_correctly_signed_callback_verifies(): void
    {
        $this->assertTrue($this->hostedGateway()->verifyCallback($this->callbackPayload()));
    }

    public function test_a_tampered_callback_is_rejected(): void
    {
        $this->assertFalse($this->hostedGateway()->verifyCallback($this->tamperedCallbackPayload()));
    }

    public function test_only_the_explicit_status_counts_as_success(): void
    {
        $gateway = $this->hostedGateway();

        $this->assertTrue($gateway->isSuccessfulStatus($this->successStatus()));
        $this->assertFalse($gateway->isSuccessfulStatus($this->failureStatus()));
        $this->assertFalse($gateway->isSuccessfulStatus(''));
    }

    public function test_callback_reference_is_extracted_from_a_valid_payload(): void
    {
        $reference = $this->hostedGateway()->callbackReference($this->callbackPayload());

        $this->assertIsString($reference);
        $this->assertNotSame('', $reference);
    }

    public function test_failure_reason_is_a_non_empty_message(): void
    {
        $reason = $this->hostedGateway()->failureReason($this->failureStatus());

        $this->assertNotSame('', $reason);
    }
}
