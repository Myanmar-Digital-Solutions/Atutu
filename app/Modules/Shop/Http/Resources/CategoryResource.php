<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\Shop\Models\ShopCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ShopCategory
 */
class CategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vendor_id' => $this->vendor_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'position' => $this->position,
            'is_active' => (bool) $this->is_active,
            'products_count' => isset($this->products_count)
                ? (int) $this->products_count
                : null,
        ];
    }
}
