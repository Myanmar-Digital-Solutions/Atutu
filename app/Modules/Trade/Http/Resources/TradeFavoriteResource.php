<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeFavorite;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeFavorite
 */
class TradeFavoriteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => match ($this->favoritable_type) {
                TradeProduct::class => 'product',
                TradeListing::class => 'listing',
                TradeOrganization::class => 'organization',
                default => 'unknown',
            },
            'favoritable' => $this->whenLoaded('favoritable', fn () => $this->resolveFavoritable($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    private function resolveFavoritable(Request $request): mixed
    {
        if ($this->favoritable === null) {
            return null;
        }

        return match ($this->favoritable::class) {
            TradeProduct::class => (new TradeProductResource($this->favoritable))->resolve($request),
            TradeListing::class => (new TradeListingResource($this->favoritable))->resolve($request),
            TradeOrganization::class => (new TradeSupplierResource($this->favoritable))->resolve($request),
            default => null,
        };
    }
}
