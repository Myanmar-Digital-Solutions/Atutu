<?php

namespace App\Modules\Donations\Http\Resources;

use App\Modules\Donations\Models\DonationCampaignUpdate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DonationCampaignUpdate
 */
class DonationCampaignUpdateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'campaign_id' => $this->donation_campaign_id,
            'title' => $this->title,
            'body' => $this->body,
            'image_url' => $this->image_url,
            'published_at' => optional($this->published_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
