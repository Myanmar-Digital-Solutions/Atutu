<?php

namespace App\Modules\Bills\Http\Resources;

use App\Modules\Bills\Models\BillProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillProduct */
class BillProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'type' => $this->type,
            'amount' => $this->amount,
            'validity_days' => $this->validity_days,
            'description' => $this->description,
            'provider' => $this->whenLoaded('provider', fn () => (new BillProviderResource($this->provider))->resolve($request)),
        ];
    }
}
