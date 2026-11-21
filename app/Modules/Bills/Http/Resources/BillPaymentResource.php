<?php

namespace App\Modules\Bills\Http\Resources;

use App\Modules\Bills\Models\BillPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillPayment */
class BillPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $metadata = is_array($this->metadata) ? $this->metadata : [];

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status,
            'kind' => $this->kind,
            'category' => $this->provider?->category,
            'provider' => $this->whenLoaded('provider', fn () => (new BillProviderResource($this->provider))->resolve($request)),
            'product' => $this->whenLoaded('product', fn () => $this->product === null
                ? null
                : (new BillProductResource($this->product))->resolve($request)),
            'account_number' => $this->account_number,
            'customer_name' => $this->customer_name,
            'amount' => $this->amount,
            'fee' => $this->fee,
            'total' => $this->total,
            'currency' => $this->currency,
            'account_label' => $metadata['account_label'] ?? null,
            'bill' => $metadata['bill'] ?? null,
            'validity_days' => $metadata['validity_days'] ?? null,
            'paid_at' => optional($this->paid_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
