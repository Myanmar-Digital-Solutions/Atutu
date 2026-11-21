<?php

namespace App\Modules\Payments\Services;

use App\Modules\Integrations\Services\IntegrationEventBridge;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentSettlement;
use App\Modules\Payments\Settlement\SettlementRegistry;
use App\Modules\Payments\Support\SettlementModules;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Single write path for settlement records and settlement integration events.
 * Every module payment reaches it through the Payment observer, so modules do
 * not need their own event wiring.
 */
class SettlementService
{
    public function __construct(
        private readonly SettlementRegistry $registry,
        private readonly IntegrationEventBridge $integrations,
    ) {}

    /**
     * Mark the payment's module subject settled. Safe to call repeatedly: a
     * settled record is never re-emitted or downgraded.
     *
     * @param  array<string, mixed>  $details
     */
    public function recordSucceeded(Payment $payment, array $details = []): PaymentSettlement
    {
        $mapping = SettlementModules::for($payment);

        $settlement = PaymentSettlement::query()->firstOrNew(['payment_id' => $payment->id]);
        $alreadySettled = $settlement->exists
            && $settlement->status === PaymentSettlement::STATUS_SETTLED;

        $metadata = (array) ($settlement->metadata ?? []);

        if ($details !== []) {
            $metadata = array_merge($metadata, $details);
        }

        $settlement->fill([
            'module' => $mapping['module'],
            'event' => $mapping['event'],
            'status' => PaymentSettlement::STATUS_SETTLED,
            'amount' => (int) $payment->amount,
            'commission_amount' => (int) ($details['commission']
                ?? data_get($payment->metadata, 'commission_amount', 0)),
            'currency' => (string) $payment->currency,
            'reference' => $details['reference']
                ?? ($payment->gateway_reference ?: $payment->reference),
            'handler' => $details['handler'] ?? $settlement->handler,
            'error' => null,
            'metadata' => $metadata === [] ? null : $metadata,
            'settled_at' => $settlement->settled_at ?? now(),
        ]);

        $settlement->save();

        if (! $alreadySettled) {
            $this->emit($settlement, $payment);
        }

        return $settlement;
    }

    public function recordRefunded(Payment $payment): PaymentSettlement
    {
        $mapping = SettlementModules::for($payment);

        $settlement = PaymentSettlement::query()->firstOrNew(['payment_id' => $payment->id]);
        $alreadyRefunded = $settlement->exists
            && $settlement->status === PaymentSettlement::STATUS_REFUNDED;

        $settlement->fill([
            'module' => $mapping['module'],
            'event' => $mapping['event'],
            'status' => PaymentSettlement::STATUS_REFUNDED,
            'amount' => (int) $payment->amount,
            'currency' => (string) $payment->currency,
            'reference' => $payment->gateway_reference ?: $payment->reference,
            'error' => null,
        ]);

        $settlement->save();

        if (! $alreadyRefunded) {
            $this->emit($settlement, $payment, 'refunded');
        }

        return $settlement;
    }

    public function recordFailed(Payment $payment, ?string $error = null): PaymentSettlement
    {
        $mapping = SettlementModules::for($payment);

        $settlement = PaymentSettlement::query()->firstOrNew(['payment_id' => $payment->id]);

        if ($settlement->exists && $settlement->status === PaymentSettlement::STATUS_SETTLED) {
            return $settlement;
        }

        $alreadyFailed = $settlement->exists
            && $settlement->status === PaymentSettlement::STATUS_FAILED;

        $settlement->fill([
            'module' => $mapping['module'],
            'event' => $mapping['event'],
            'status' => PaymentSettlement::STATUS_FAILED,
            'amount' => (int) $payment->amount,
            'currency' => (string) $payment->currency,
            'reference' => $payment->gateway_reference ?: $payment->reference,
            'attempts' => (int) $settlement->attempts + 1,
            'error' => $error === null ? null : mb_substr($error, 0, 500),
        ]);

        $settlement->save();

        if (! $alreadyFailed) {
            $this->emit($settlement, $payment, 'settlement_failed');
        }

        return $settlement;
    }

    /**
     * Run the module handler for a payment that a provider has confirmed, then
     * record the outcome. A handler failure is recorded and re-thrown so the
     * caller can keep the payment retryable.
     */
    public function completeGatewaySettlement(Payment $payment): PaymentSettlement
    {
        $handler = $this->registry->for($payment);

        try {
            $details = $handler->settle($payment);
        } catch (Throwable $exception) {
            $this->recordFailed($payment, $exception->getMessage());

            throw $exception;
        }

        return $this->recordSucceeded($payment, [
            'handler' => class_basename($handler),
            ...$details,
        ]);
    }

    /**
     * Re-run a failed settlement for an already successful payment.
     */
    public function retry(PaymentSettlement $settlement): PaymentSettlement
    {
        $payment = $settlement->payment;

        if ($payment === null || ! $payment->isSucceeded()) {
            throw ValidationException::withMessages([
                'settlement' => ['Only a successful payment can be settled.'],
            ]);
        }

        return $this->completeGatewaySettlement($payment);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function emit(PaymentSettlement $settlement, Payment $payment, ?string $event = null): void
    {
        $this->integrations->event(
            $event === null ? $settlement->event : $settlement->module.'.'.$event,
            [
                'settlement_id' => $settlement->id,
                'payment_id' => $payment->id,
                'payment_reference' => $payment->reference,
                'module' => $settlement->module,
                'status' => $settlement->status,
                'amount' => (int) $settlement->amount,
                'commission_amount' => (int) $settlement->commission_amount,
                'currency' => $settlement->currency,
                'gateway' => $payment->gateway,
                'user_id' => (int) $payment->user_id,
                'subject_type' => $payment->subject_type === null
                    ? null
                    : class_basename($payment->subject_type),
                'subject_id' => $payment->subject_id === null ? null : (int) $payment->subject_id,
                'reference' => $settlement->reference,
                'settled_at' => $settlement->settled_at?->toIso8601String(),
            ],
        );
    }
}
