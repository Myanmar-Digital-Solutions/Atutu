<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeInspectionProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeInspectionProvider
 */
class TradeInspectionProviderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'coverage' => $this->coverage,
            'base_fee' => (int) $this->base_fee,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'is_active' => (bool) $this->is_active,
            'organization' => $this->whenLoaded('organization', fn () => $this->organization === null
                ? null
                : (new TradeSupplierResource($this->organization))->resolve($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
