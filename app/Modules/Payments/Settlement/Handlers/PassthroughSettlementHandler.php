<?php

namespace App\Modules\Payments\Settlement\Handlers;

use App\Modules\Payments\Contracts\SettlementHandler;
use App\Modules\Payments\Models\Payment;

/**
 * Wallet and manual payments are settled by the module that created them, so
 * there is no second money movement to run here. The settlement record and
 * integration event are still written.
 */
class PassthroughSettlementHandler implements SettlementHandler
{
    public function settle(Payment $payment): array
    {
        return [];
    }
}
