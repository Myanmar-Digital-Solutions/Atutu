<?php

namespace App\Modules\Payments\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\HostedPaymentGatewayManager;
use App\Modules\Payments\Models\Payment;
use App\Modules\Shop\Models\Order;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Hosted checkout orchestration: create a pending Payment, send the buyer to
 * the provider, and settle only from a verified server-to-server callback.
 */
class HostedPaymentService
{
    public function __construct(
        private readonly HostedPaymentGatewayManager $gateways,
        private readonly WalletService $wallets,
        private readonly SettlementService $settlements,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * The active hosted provider's environment ("sandbox" or "live"), surfaced
     * in the API and admin UI so test money is never mistaken for real settlement.
     */
    public function mode(): string
    {
        return $this->gateways->driver()->mode();
    }

    /**
     * @return array{0: Payment, 1: string}
     */
    public function startWalletTopUp(User $user, int $amount): array
    {
        $minimum = max(1, (int) config('atutu.payments.min_topup', 1000));
        $maximum = max($minimum, (int) config('atutu.payments.max_topup', 5000000));

        if ($amount < $minimum || $amount > $maximum) {
            throw ValidationException::withMessages([
                'amount' => ["Top-up amount must be between {$minimum} and {$maximum}."],
            ]);
        }

        $payment = $this->createPayment($user, $amount, 'Wallet top-up', null, 'wallet_topup', [
            ['name' => 'Wallet top-up', 'amount' => $amount],
        ]);

        return [$payment['payment'], $payment['redirect_url']];
    }

    /**
     * @return array{0: Payment, 1: string, 2: Order}
     */
    public function startOrderPayment(Order $order, User $user): array
    {
        if ($order->user_id !== $user->id) {
            abort(404);
        }

        if ($order->payment_status === Order::PAYMENT_PAID) {
            throw ValidationException::withMessages([
                'order' => ['This order is already paid.'],
            ]);
        }

        if (! $order->canBePaid()) {
            throw ValidationException::withMessages([
                'order' => [$order->payment_due_at !== null && $order->payment_due_at->isPast()
                    ? 'The payment window for this order has expired.'
                    : 'This order can no longer be paid.'],
            ]);
        }

        $created = $this->createPayment(
            $user,
            (int) $order->total,
            'Order '.$order->number,
            $order,
            'order',
            [['name' => 'Order '.$order->number, 'amount' => (int) $order->total]],
            ['order_number' => $order->number],
        );

        return [$created['payment'], $created['redirect_url'], $order];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(array $payload, string $provider = 'wave'): Payment
    {
        $driver = $this->gateways->driver($provider);

        if (! $driver->verifyCallback($payload)) {
            throw new RuntimeException('Invalid '.ucfirst($driver->name()).' callback hash.', 401);
        }

        $reference = $driver->callbackReference($payload);

        if ($reference === null) {
            throw new RuntimeException(ucfirst($driver->name()).' callback is missing the merchant reference.', 422);
        }

        $payment = Payment::query()
            ->where('gateway', $driver->name())
            ->where('gateway_reference', $reference)
            ->first();

        if ($payment === null) {
            throw new RuntimeException('Unknown '.ucfirst($driver->name()).' payment reference.', 404);
        }

        if ((int) ($payload['amount'] ?? 0) !== (int) $payment->amount) {
            throw new RuntimeException(ucfirst($driver->name()).' callback amount does not match the payment.', 422);
        }

        $status = (string) ($payload['status'] ?? '');

        if (! $driver->isSuccessfulStatus($status)) {
            $this->markFailed($payment, $driver->failureReason($status));

            return $payment->refresh();
        }

        $credited = false;
        $settledNow = false;

        DB::transaction(function () use ($payment, $payload, &$credited, &$settledNow): void {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->isSucceeded() || ! $locked->isPending()) {
                return;
            }

            $metadata = (array) ($locked->metadata ?? []);
            $metadata['provider_transaction_id'] = (string) ($payload['transactionId'] ?? '');
            $metadata['provider_payment_request_id'] = (string) ($payload['paymentRequestId'] ?? '');

            // Keep the Wave keys for existing operators and reconciliation jobs.
            $metadata['wave_transaction_id'] = $metadata['provider_transaction_id'];
            $metadata['wave_payment_request_id'] = $metadata['provider_payment_request_id'];

            $locked->forceFill([
                'status' => Payment::STATUS_SUCCEEDED,
                'channel_reference' => (string) ($payload['transactionId'] ?? ''),
                'paid_at' => now(),
                'failure_reason' => null,
                'metadata' => $metadata,
            ])->saveQuietly();

            $settledNow = true;

            if (($metadata['purpose'] ?? null) === 'wallet_topup') {
                $this->wallets->credit(
                    $locked->user,
                    $locked->amount,
                    WalletTransaction::REASON_TOPUP,
                    $locked,
                    'Wallet top-up',
                    [],
                    $this->wallets->gatewayAccount($locked->gateway, (string) $locked->currency),
                );

                $credited = true;
            }
        });

        $payment->refresh();

        if ($credited) {
            $this->notifications->notify(
                $payment->user,
                'wallet.topup',
                'Top-up successful',
                Money::format($payment->amount, $payment->currency).' was added to your wallet.',
                [
                    'payment_id' => $payment->id,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                ],
            );
        }

        if ($settledNow) {
            $this->settleModule($payment);
        }

        return $payment->refresh();
    }

    /**
     * Settle the module subject behind a verified callback through the handler
     * registry. The provider already has the money, so a failure here must be
     * recorded and retryable rather than crash the callback response.
     */
    private function settleModule(Payment $payment): void
    {
        try {
            $this->settlements->completeGatewaySettlement($payment);
        } catch (Throwable $exception) {
            Log::error('Provider payment succeeded but the module subject could not be settled.', [
                'payment_id' => $payment->id,
                'purpose' => data_get($payment->metadata, 'purpose'),
                'subject_id' => $payment->subject_id,
                'error' => $exception->getMessage(),
            ]);

            $metadata = (array) ($payment->metadata ?? []);
            $metadata['settlement_error'] = Str::limit($exception->getMessage(), 500, '');

            $payment->forceFill(['metadata' => $metadata])->saveQuietly();
        }
    }

    private function markFailed(Payment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason): void {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if (! $locked->isPending()) {
                return;
            }

            $locked->forceFill([
                'status' => Payment::STATUS_FAILED,
                'failure_reason' => Str::limit($reason, 255, ''),
            ])->save();
        });
    }

    /**
     * @param  list<array{name: string, amount: int}>  $items
     * @param  array<string, mixed>  $metadata
     * @return array{payment: Payment, redirect_url: string}
     */
    private function createPayment(
        User $user,
        int $amount,
        string $description,
        ?Order $order,
        string $purpose,
        array $items,
        array $metadata = [],
    ): array {
        $driver = $this->gateways->driver();
        $reference = 'PAY-'.now()->format('ymd').'-'.strtoupper(Str::random(8));

        $payment = Payment::query()->create([
            'user_id' => $user->id,
            'gateway' => $driver->name(),
            'gateway_reference' => $reference,
            'reference' => $reference,
            'amount' => $amount,
            'currency' => (string) config('atutu.payments.currency', 'ATT'),
            'status' => Payment::STATUS_PENDING,
            'description' => Str::limit($description, 255, ''),
            'subject_type' => $order?->getMorphClass(),
            'subject_id' => $order?->getKey(),
            'metadata' => array_merge($metadata, [
                'purpose' => $purpose,
                'provider' => $driver->name(),
                'provider_reference_id' => $reference,
                // Legacy key kept for existing Wave reconciliation and tests.
                'wave_merchant_reference_id' => $reference,
            ]),
        ]);

        try {
            $result = $driver->createPayment([
                'amount' => $amount,
                'currency' => $payment->currency,
                'order_id' => (string) $payment->id,
                'merchant_reference_id' => $reference,
                'description' => $description,
                'items' => $items,
            ]);
        } catch (Throwable $exception) {
            $payment->forceFill([
                'status' => Payment::STATUS_FAILED,
                'failure_reason' => Str::limit($exception->getMessage(), 255, ''),
            ])->save();

            Log::error('Could not start a hosted '.$driver->name().' payment.', [
                'payment_id' => $payment->id,
                'error' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'payment' => ['The payment provider is unavailable. Please try again later.'],
            ]);
        }

        $metadata = (array) ($payment->metadata ?? []);
        $metadata['provider_transaction_id'] = $result['transaction_id'];
        $metadata['provider_order_id'] = (string) $payment->id;
        $metadata['wave_transaction_id'] = $result['transaction_id'];
        $metadata['wave_order_id'] = (string) $payment->id;

        $payment->forceFill([
            'channel_reference' => $result['transaction_id'],
            'metadata' => $metadata,
        ])->save();

        return [
            'payment' => $payment->refresh(),
            'redirect_url' => $result['redirect_url'],
        ];
    }
}
