<?php

namespace App\Modules\Payments\Settlement\Handlers;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Services\HireSettlementService;
use App\Modules\Payments\Contracts\SettlementHandler;
use App\Modules\Payments\Models\Payment;
use RuntimeException;

class HireInvoiceSettlementHandler implements SettlementHandler
{
    public function __construct(private readonly HireSettlementService $settlements) {}

    public function settle(Payment $payment): array
    {
        $invoice = $payment->subject;

        if (! $invoice instanceof HireInvoice) {
            throw new RuntimeException('The payment is not linked to a HireMe invoice.');
        }

        $result = $this->settlements->settleFromGateway($payment);

        return [
            'invoice_id' => $result['invoice']->id,
            'invoice_number' => $result['invoice']->number,
            'commission' => (int) ($result['commission'] ?? 0),
            'professional_payout' => (int) ($result['professional_payout'] ?? 0),
            'mode' => data_get($result, 'settlement.mode'),
            'channel' => data_get($result, 'settlement.channel'),
        ];
    }
}
