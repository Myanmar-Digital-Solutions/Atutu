<?php

namespace App\Modules\Payments;

use App\Modules\Payments\Contracts\HostedPaymentGateway;
use App\Modules\Payments\Drivers\WavePaymentGateway;
use InvalidArgumentException;

class HostedPaymentGatewayManager
{
    public function driver(?string $name = null): HostedPaymentGateway
    {
        $name ??= (string) config('atutu.payments.hosted.driver', 'wave');

        return match ($name) {
            'wave' => new WavePaymentGateway,
            default => throw new InvalidArgumentException("Unsupported hosted payment gateway [{$name}]."),
        };
    }
}
