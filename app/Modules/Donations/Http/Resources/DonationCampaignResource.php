<?php

namespace App\Modules\Donations\Http\Resources;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationCampaignUpdate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DonationCampaign
 */
class DonationCampaignResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $raised = $this->raisedAmount();
        $goal = (int) $this->goal_amount;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'organization' => $this->organization,
            'category' => $this->category,
            'description' => $this->description,
            'image_url' => $this->image_url,
            'goal_amount' => $goal,
            'raised_amount' => $raised,
            'donor_count' => $this->donorCount(),
            'progress_percent' => $goal > 0
                ? round(min(1, $raised / $goal) * 100, 1)
                : null,
            'currency' => $this->currency,
            'state' => $this->state(),
            'is_open' => $this->isOpen(),
            'is_paused' => $this->isPaused(),
            'is_closed' => $this->isClosed(),
            'goal_reached' => $this->goalReached(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'is_featured' => (bool) $this->is_featured,
            'updates_count' => $this->whenCounted('updates'),
            'updates' => $this->whenLoaded('updates', fn () => $this->updates
                ->map(fn (DonationCampaignUpdate $update) => (new DonationCampaignUpdateResource($update))->resolve($request))
                ->values()
                ->all()),
            'recent_donors' => $this->whenLoaded('donations', fn () => $this->donations
                ->where('anonymous', false)
                ->where('status', Donation::STATUS_COMPLETED)
                ->take(8)
                ->map(fn (Donation $donation) => [
                    'name' => $donation->user?->displayName() ?? 'Supporter',
                    'amount' => $donation->amount,
                    'message' => $donation->message,
                    'created_at' => optional($donation->created_at)->toIso8601String(),
                ])
                ->values()
                ->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    private function raisedAmount(): int
    {
        if ($this->donations_sum_amount !== null) {
            return (int) $this->donations_sum_amount;
        }

        if ($this->relationLoaded('donations')) {
            return (int) $this->donations
                ->where('status', Donation::STATUS_COMPLETED)
                ->sum('amount');
        }

        return (int) $this->donations()
            ->where('status', Donation::STATUS_COMPLETED)
            ->sum('amount');
    }

    private function donorCount(): int
    {
        if ($this->donations_count !== null) {
            return (int) $this->donations_count;
        }

        if ($this->relationLoaded('donations')) {
            return $this->donations
                ->where('status', Donation::STATUS_COMPLETED)
                ->count();
        }

        return (int) $this->donations()
            ->where('status', Donation::STATUS_COMPLETED)
            ->count();
    }
}
