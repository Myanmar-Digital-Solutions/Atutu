<?php

namespace App\Modules\Wallet\Http\Resources;

use App\Modules\Payments\Http\Resources\PaymentMethodResource;
use App\Modules\Wallet\Models\WalletWithdrawal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WalletWithdrawal
 */
class WalletWithdrawalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'amount' => $this->amount,
            'fee' => (int) $this->fee,
            'net_amount' => (int) ($this->net_amount ?? $this->amount),
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'can_cancel' => $this->isPending(),
            'payment_method_id' => $this->payment_method_id,
            'reference' => $this->gateway_reference,
            'failure_reason' => $this->failure_reason,
            'review_note' => $this->review_note,
            'reviewed_at' => optional($this->reviewed_at)->toIso8601String(),
            'payment_method' => $this->whenLoaded('paymentMethod', fn () => $this->paymentMethod === null
                ? null
                : (new PaymentMethodResource($this->paymentMethod))->resolve($request)),
            'processed_at' => optional($this->processed_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
