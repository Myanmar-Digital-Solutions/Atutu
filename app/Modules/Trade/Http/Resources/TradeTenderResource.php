<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeTender;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeTender
 */
class TradeTenderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $bidsVisible = (bool) ($this->bids_visible ?? false);

        return [
            'id' => $this->id,
            'number' => $this->number,
            'agency_org_id' => $this->agency_org_id,
            'created_by' => $this->created_by,
            'title' => $this->title,
            'description' => $this->description,
            'method' => $this->method,
            'category' => $this->category,
            'budget' => (int) $this->budget,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'submission_deadline_at' => optional($this->submission_deadline_at)->toIso8601String(),
            'opening_at' => optional($this->opening_at)->toIso8601String(),
            'evaluation_deadline_at' => optional($this->evaluation_deadline_at)->toIso8601String(),
            'evaluation_method' => $this->evaluation_method,
            'evaluation_criteria' => $this->evaluation_criteria,
            'eligibility' => $this->eligibility,
            'requires_bid_bond' => (bool) $this->requires_bid_bond,
            'bid_bond_amount' => $this->bid_bond_amount === null ? null : (int) $this->bid_bond_amount,
            'status' => $this->status,
            'awarded_bid_id' => $this->awarded_bid_id,
            'awarded_at' => optional($this->awarded_at)->toIso8601String(),
            'published_at' => optional($this->published_at)->toIso8601String(),
            'closed_at' => optional($this->closed_at)->toIso8601String(),
            'opened_at' => optional($this->opened_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'is_public' => $this->isPublic(),
            'is_accepting_bids' => $this->isAcceptingBids(),
            'is_opened' => $this->isOpened(),
            'sealed' => ! $this->isOpened(),
            'bids_count' => $this->when($bidsVisible || $this->isOpened(), fn () => (int) ($this->bids_count ?? $this->bids()->count())),
            'lots' => $this->whenLoaded('lots', fn () => TradeTenderLotResource::collection($this->lots)->resolve($request)),
            'clarifications' => $this->whenLoaded('clarifications', fn () => $this->clarifications->map(fn ($clarification) => [
                'id' => $clarification->id,
                'question' => $clarification->question,
                'answer' => $clarification->answer,
                'asked_by_org_id' => $clarification->asked_by_org_id,
                'answered_at' => optional($clarification->answered_at)->toIso8601String(),
                'is_public' => (bool) $clarification->is_public,
                'created_at' => optional($clarification->created_at)->toIso8601String(),
            ])->values()->all()),
            'agency' => $this->whenLoaded('agency', fn () => $this->organizationSummary($this->agency)),
            'awarded_bid' => $this->whenLoaded('awardedBid', fn () => $this->awardedBid === null ? null : [
                'id' => $this->awardedBid->id,
                'supplier_org_id' => $this->awardedBid->supplier_org_id,
                'total_amount' => (int) $this->awardedBid->total_amount,
                'currency' => $this->awardedBid->currency,
                'currency_exponent' => (int) $this->awardedBid->currency_exponent,
            ]),
            'orders_count' => $this->when(isset($this->orders_count), fn () => (int) $this->orders_count),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function organizationSummary(?TradeOrganization $organization): ?array
    {
        if ($organization === null) {
            return null;
        }

        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'slug' => $organization->slug,
            'kind' => $organization->kind,
            'country_code' => $organization->country_code,
            'logo_url' => $organization->logo_url,
            'verification_status' => $organization->verification_status,
            'is_verified' => $organization->isVerified(),
        ];
    }
}
