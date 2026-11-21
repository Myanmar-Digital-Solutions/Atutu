<?php

namespace App\Modules\Payments\Console\Commands;

use App\Modules\Payments\Models\Payment;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Services\CheckoutService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RetryOrderSettlement extends Command
{
    protected $signature = 'payments:retry-settlement {--limit=100}';

    protected $description = 'Retry settling orders whose Wave payment succeeded but checkout settlement failed.';

    private const MAX_ATTEMPTS = 5;

    public function handle(CheckoutService $checkout): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $payments = Payment::query()
            ->where('status', Payment::STATUS_SUCCEEDED)
            ->where('metadata->purpose', 'order')
            ->whereNotNull('metadata->settlement_error')
            ->whereNull('metadata->manual_refund_required')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $settled = 0;
        $flagged = 0;

        foreach ($payments as $payment) {
            try {
                $order = $payment->subject;

                if (! $order instanceof Order) {
                    $flagged += $this->flagForManualRefund($payment, 'The payment is not linked to an order.');

                    continue;
                }

                if ($order->payment_status === Order::PAYMENT_PAID) {
                    $this->clearError($payment);
                    $settled++;

                    continue;
                }

                $checkout->markPaidFromGateway($order, $payment, 'Paid with Wave');
                $this->clearError($payment);
                $settled++;
            } catch (Throwable $exception) {
                $flagged += $this->recordFailure($payment, $exception->getMessage());
            }
        }

        $this->info("Settled {$settled} order payment(s); flagged {$flagged} for manual refund.");

        return self::SUCCESS;
    }

    private function clearError(Payment $payment): void
    {
        $metadata = (array) ($payment->metadata ?? []);
        unset($metadata['settlement_error'], $metadata['settlement_attempts']);

        $payment->forceFill(['metadata' => $metadata])->save();
    }

    private function recordFailure(Payment $payment, string $error): int
    {
        $metadata = (array) ($payment->metadata ?? []);
        $attempts = (int) ($metadata['settlement_attempts'] ?? 0) + 1;
        $metadata['settlement_attempts'] = $attempts;
        $metadata['settlement_error'] = Str::limit($error, 500, '');

        if ($attempts < self::MAX_ATTEMPTS) {
            $payment->forceFill(['metadata' => $metadata])->save();

            return 0;
        }

        return $this->flagForManualRefund($payment, $error, $attempts);
    }

    private function flagForManualRefund(Payment $payment, string $error, int $attempts = self::MAX_ATTEMPTS): int
    {
        $metadata = (array) ($payment->metadata ?? []);
        $metadata['settlement_attempts'] = $attempts;
        $metadata['settlement_error'] = Str::limit($error, 500, '');
        $metadata['manual_refund_required'] = true;

        $payment->forceFill(['metadata' => $metadata])->save();

        Log::error('Wave payment cannot be settled automatically; manual refund required.', [
            'payment_id' => $payment->id,
            'order_id' => $payment->subject_id,
            'error' => $error,
        ]);

        return 1;
    }
}
