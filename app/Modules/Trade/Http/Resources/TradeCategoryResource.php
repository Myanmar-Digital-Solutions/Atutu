<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeCategory
 */
class TradeCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'slug' => $this->slug,
            'name_en' => $this->name_en,
            'name_my' => $this->name_my,
            'icon' => $this->icon,
            'applies_to' => $this->applies_to,
            'position' => (int) $this->position,
            'is_active' => (bool) $this->is_active,
            'children' => $this->whenLoaded('children', fn () => self::collection($this->children)->resolve($request)),
        ];
    }
}
