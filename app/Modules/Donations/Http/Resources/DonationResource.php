<?php

namespace App\Modules\Donations\Http\Resources;

use App\Modules\Donations\Models\Donation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Donation
 */
class DonationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isMine = $viewer !== null && $viewer->id === $this->user_id;

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'amount' => $this->amount,
            'currency' => (string) ($this->currency ?: ($this->campaign?->currency ?? config('atutu.donations.currency', 'MMK'))),
            'message' => $this->message,
            'anonymous' => (bool) $this->anonymous,
            'status' => $this->status,
            'is_refunded' => $this->isRefunded(),
            'refunded_at' => optional($this->refunded_at)->toIso8601String(),
            'donor_name' => $this->anonymous ? null : $this->user?->displayName(),
            'is_mine' => $isMine,
            'recurring_plan_id' => $this->recurring_plan_id,
            'campaign' => $this->whenLoaded('campaign', fn () => [
                'id' => $this->campaign->id,
                'title' => $this->campaign->title,
                'slug' => $this->campaign->slug,
                'organization' => $this->campaign->organization,
                'image_url' => $this->campaign->image_url,
                'category' => $this->campaign->category,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
