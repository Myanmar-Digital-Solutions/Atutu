<?php

namespace App\Modules\Ads\Http\Resources;

use App\Modules\Ads\Models\AdCampaign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdCampaign
 */
class AdCampaignResource extends JsonResource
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
            'target_location' => $this->target_location,
            'target_audience' => $this->target_audience,
            'duration_days' => (int) $this->duration_days,
            'budget' => (int) $this->budget,
            'cpm' => (int) $this->cpm,
            'spent' => (int) $this->spent,
            'remaining_budget' => $this->remainingBudget(),
            'impressions' => (int) $this->impressions_count,
            'reach' => (int) $this->reach_count,
            'clicks' => (int) $this->clicks_count,
            'engagement_rate' => $this->engagementRate(),
            'status' => $this->status,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'paused_at' => optional($this->paused_at)->toIso8601String(),
            'reviewed_at' => optional($this->reviewed_at)->toIso8601String(),
            'review_note' => $this->review_note,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
