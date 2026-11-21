<?php

namespace App\Modules\Payments\Observers;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\SettlementService;

/**
 * Every module writes its money movement through a Payment row, so observing
 * status transitions is the one place that can emit settlement integration
 * events for Shop, HireMe, Trade, Taxi, Bills, Donations, Learning,
 * Memberships, Business accounts, Jobs, Ads, Marketplace and PointBid alike.
 */
class PaymentObserver
{
    public function __construct(private readonly SettlementService $settlements) {}

    public function created(Payment $payment): void
    {
        match ($payment->status) {
            Payment::STATUS_SUCCEEDED => $this->settlements->recordSucceeded($payment),
            Payment::STATUS_FAILED => $this->settlements->recordFailed(
                $payment,
                $payment->failure_reason,
            ),
            default => null,
        };
    }

    public function updated(Payment $payment): void
    {
        if (! $payment->wasChanged('status')) {
            return;
        }

        match ($payment->status) {
            Payment::STATUS_SUCCEEDED => $this->settlements->recordSucceeded($payment),
            Payment::STATUS_REFUNDED => $this->settlements->recordRefunded($payment),
            Payment::STATUS_FAILED => $this->settlements->recordFailed(
                $payment,
                $payment->failure_reason,
            ),
            default => null,
        };
    }
}
