<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\Shop\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderItem
 */
class OrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_variant_id' => $this->product_variant_id,
            'product_type' => $this->product_type,
            'vendor_id' => $this->vendor_id,
            'name' => $this->name,
            'variant_name' => $this->variant_name,
            'options' => $this->selectedOptions(),
            'option_label' => collect($this->selectedOptions())->pluck('name')->filter()->implode(', '),
            'sku' => $this->sku,
            'unit_price' => $this->unit_price,
            'quantity' => $this->quantity,
            'line_total' => $this->line_total,
        ];
    }
}
