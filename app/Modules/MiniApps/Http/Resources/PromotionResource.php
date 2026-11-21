<?php

namespace App\Modules\MiniApps\Http\Resources;

use App\Modules\MiniApps\Models\Promotion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Promotion
 */
class PromotionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'business_id' => $this->business_id,
            'business' => $this->whenLoaded('business', fn () => $this->business === null
                ? null
                : [
                    'id' => $this->business->id,
                    'name' => $this->business->name,
                    'slug' => $this->business->slug,
                    'category' => $this->business->category,
                    'logo_url' => $this->business->logo_url,
                ]),
            'title' => $this->title,
            'description' => $this->description,
            'code' => $this->code,
            'discount_label' => $this->discount_label,
            'image_url' => $this->image_url,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
        ];
    }
}
