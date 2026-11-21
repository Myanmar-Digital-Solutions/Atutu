<?php

namespace App\Modules\Payments\Settlement;

use App\Modules\Payments\Contracts\SettlementHandler;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Settlement\Handlers\HireInvoiceSettlementHandler;
use App\Modules\Payments\Settlement\Handlers\PassthroughSettlementHandler;
use App\Modules\Payments\Settlement\Handlers\ShopOrderSettlementHandler;
use App\Modules\Payments\Settlement\Handlers\WalletTopUpSettlementHandler;

/**
 * Resolves the handler for a payment purpose. Unknown purposes settle through
 * the passthrough handler because the module already posted its ledger legs
 * when it created the payment.
 */
class SettlementRegistry
{
    /**
     * @var array<string, class-string<SettlementHandler>>
     */
    private const HANDLERS = [
        'wallet_topup' => WalletTopUpSettlementHandler::class,
        'order' => ShopOrderSettlementHandler::class,
        'hire_me_invoice' => HireInvoiceSettlementHandler::class,
    ];

    public function for(Payment $payment): SettlementHandler
    {
        $purpose = strtolower(trim((string) data_get($payment->metadata, 'purpose', '')));
        $handler = self::HANDLERS[$purpose] ?? PassthroughSettlementHandler::class;

        return app($handler);
    }
}
