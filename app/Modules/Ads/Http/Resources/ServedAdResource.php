<?php

namespace App\Modules\Ads\Http\Resources;

use App\Modules\Ads\Models\AdCampaign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdCampaign
 */
class ServedAdResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slot' => $this->slot,
            'size' => $this->size,
            'headline' => $this->headline,
            'tagline' => $this->tagline,
            'image_url' => $this->imageUrl(),
            'link_url' => $this->link_url,
        ];
    }
}
