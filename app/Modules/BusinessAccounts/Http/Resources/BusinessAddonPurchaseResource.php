<?php

namespace App\Modules\BusinessAccounts\Http\Resources;

use App\Modules\BusinessAccounts\Models\BusinessAddonPurchase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BusinessAddonPurchase
 */
class BusinessAddonPurchaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'price_paid' => $this->price_paid,
            'currency' => $this->currency,
            'auto_renew' => (bool) $this->auto_renew,
            'renewal_count' => (int) $this->renewal_count,
            'renewal_failures' => (int) $this->renewal_failures,
            'days_remaining' => $this->daysRemaining(),
            'renewed_at' => optional($this->renewed_at)->toIso8601String(),
            'addon' => $this->whenLoaded(
                'addon',
                fn () => $this->addon === null
                    ? null
                    : (new BusinessAddonResource($this->addon))->resolve($request),
            ),
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'is_active' => $this->isCurrent(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
