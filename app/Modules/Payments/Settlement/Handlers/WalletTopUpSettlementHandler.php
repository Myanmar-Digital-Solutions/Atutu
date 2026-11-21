<?php

namespace App\Modules\Payments\Settlement\Handlers;

use App\Modules\Payments\Contracts\SettlementHandler;
use App\Modules\Payments\Models\Payment;

/**
 * The wallet credit is posted inside the callback transaction (so a failed
 * credit cannot leave a succeeded payment without money), so settlement here
 * only reports the ledger outcome.
 */
class WalletTopUpSettlementHandler implements SettlementHandler
{
    public function settle(Payment $payment): array
    {
        return [
            'purpose' => 'wallet_topup',
            'wallet_credited' => true,
        ];
    }
}
