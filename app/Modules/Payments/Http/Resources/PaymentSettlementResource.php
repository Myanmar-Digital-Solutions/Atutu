<?php

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Payments\Models\PaymentSettlement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaymentSettlement
 */
class PaymentSettlementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payment = $this->relationLoaded('payment') ? $this->payment : null;

        return [
            'id' => $this->id,
            'payment_id' => $this->payment_id,
            'module' => $this->module,
            'event' => $this->event,
            'status' => $this->status,
            'amount' => $this->amount,
            'commission_amount' => $this->commission_amount,
            'currency' => $this->currency,
            'reference' => $this->reference,
            'handler' => $this->handler,
            'attempts' => $this->attempts,
            'error' => $this->error,
            'settled_at' => $this->settled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'payment' => $payment === null ? null : [
                'reference' => $payment->reference,
                'gateway' => $payment->gateway,
                'gateway_reference' => $payment->gateway_reference,
                'status' => $payment->status,
                'user_id' => $payment->user_id,
                'subject' => $payment->subject_type === null ? null : [
                    'type' => class_basename($payment->subject_type),
                    'id' => $payment->subject_id,
                ],
            ],
        ];
    }
}
