<?php

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Payments\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaymentMethod
 */
class PaymentMethodResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'provider' => $this->provider,
            'brand' => $this->brand,
            'last4' => $this->last4,
            'label' => $this->label(),
            'holder_name' => $this->holder_name,
            'exp_month' => $this->exp_month,
            'exp_year' => $this->exp_year,
            'is_default' => (bool) $this->is_default,
            'status' => $this->status,
            'review_note' => $this->review_note,
            'has_receipt' => $this->receipt_path !== null,
            'reviewed_at' => optional($this->reviewed_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
