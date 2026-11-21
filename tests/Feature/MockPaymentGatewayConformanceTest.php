<?php

namespace Tests\Feature;

use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Drivers\MockPaymentGateway;
use Tests\Support\Conformance\PaymentGatewayConformance;

class MockPaymentGatewayConformanceTest extends PaymentGatewayConformance
{
    protected function gateway(): PaymentGateway
    {
        return new MockPaymentGateway;
    }

    public function test_simulate_failure_metadata_declines_the_charge(): void
    {
        $result = $this->gateway()->charge([
            'amount' => 5000,
            'currency' => 'ATT',
            'metadata' => ['simulate_failure' => true],
        ]);

        $this->assertSame('failed', $result['status']);
        $this->assertNull($result['reference']);
    }
}