<?php

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Payments\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'gateway' => $this->gateway,
            'description' => $this->description,
            'failure_reason' => $this->failure_reason,
            'review_note' => $this->review_note,
            'has_receipt' => $this->receipt_path !== null,
            'reviewed_at' => optional($this->reviewed_at)->toIso8601String(),
            'subject_type' => $this->subject_type === null ? null : class_basename($this->subject_type),
            'subject_id' => $this->subject_id,
            'payment_method' => $this->whenLoaded('paymentMethod', fn () => $this->paymentMethod === null
                ? null
                : (new PaymentMethodResource($this->paymentMethod))->resolve($request)),
            'paid_at' => optional($this->paid_at)->toIso8601String(),
            'refunded_at' => optional($this->refunded_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
