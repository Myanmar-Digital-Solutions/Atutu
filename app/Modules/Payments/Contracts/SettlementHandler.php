<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\Payment;

/**
 * Settles the module subject behind a successful provider payment. The handler
 * owns the module-specific money movement; the settlement service owns the
 * idempotent record and the integration event.
 */
interface SettlementHandler
{
    /**
     * @return array<string, mixed> Settlement details (commission, references, ...).
     */
    public function settle(Payment $payment): array;
}
