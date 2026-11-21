<?php

namespace App\Modules\Donations\Http\Resources;

use App\Modules\Donations\Models\DonationRecurringPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DonationRecurringPlan
 */
class DonationRecurringPlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'frequency' => $this->frequency,
            'status' => $this->status,
            'anonymous' => (bool) $this->anonymous,
            'message' => $this->message,
            'next_run_at' => optional($this->next_run_at)->toIso8601String(),
            'last_run_at' => optional($this->last_run_at)->toIso8601String(),
            'last_donation_id' => $this->last_donation_id,
            'failures' => (int) $this->failures,
            'paused_at' => optional($this->paused_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'campaign' => $this->whenLoaded('campaign', fn () => [
                'id' => $this->campaign->id,
                'title' => $this->campaign->title,
                'slug' => $this->campaign->slug,
                'organization' => $this->campaign->organization,
                'image_url' => $this->campaign->image_url,
                'category' => $this->campaign->category,
                'state' => $this->campaign->state(),
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
