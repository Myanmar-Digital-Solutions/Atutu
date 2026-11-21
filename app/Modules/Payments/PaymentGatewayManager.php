<?php

namespace App\Modules\Payments;

use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Drivers\MockPaymentGateway;
use InvalidArgumentException;

class PaymentGatewayManager
{
    public function driver(?string $name = null): PaymentGateway
    {
        $name ??= (string) config('atutu.payments.driver', 'mock');

        // Settings can overlay the boot-time config, so the production guard
        // must be re-checked on every resolution, not only at boot.
        if ($name === 'mock' && app()->isProduction() && ! (bool) config('atutu.payments.allow_mock', false)) {
            throw new \RuntimeException(
                'The mock payment gateway cannot settle payments in production. '
                .'Configure a real gateway or set ATUTU_ALLOW_MOCK_PAYMENTS=true for a controlled demo.'
            );
        }

        return match ($name) {
            'mock' => new MockPaymentGateway,
            default => throw new InvalidArgumentException("Unsupported payment gateway [{$name}]."),
        };
    }
}
