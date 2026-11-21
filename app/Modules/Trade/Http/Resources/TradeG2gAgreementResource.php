<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeG2gAgreement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeG2gAgreement
 */
class TradeG2gAgreementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'buyer_agency_org_id' => $this->buyer_agency_org_id,
            'seller_agency_org_id' => $this->seller_agency_org_id,
            'title' => $this->title,
            'description' => $this->description,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'ceiling_amount' => (int) $this->ceiling_amount,
            'consumed_amount' => (int) $this->consumed_amount,
            'remaining_amount' => $this->remaining(),
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'status' => $this->status,
            'version' => (int) $this->version,
            'supersedes_agreement_id' => $this->supersedes_agreement_id,
            'contract_id' => $this->contract_id,
            'buyer_approved_at' => optional($this->buyer_approved_at)->toIso8601String(),
            'seller_approved_at' => optional($this->seller_approved_at)->toIso8601String(),
            'is_active' => $this->isActive(),
            'buyer_agency' => $this->whenLoaded('buyerAgency', fn () => $this->organizationSummary($this->buyerAgency)),
            'seller_agency' => $this->whenLoaded('sellerAgency', fn () => $this->organizationSummary($this->sellerAgency)),
            'contract' => $this->whenLoaded('contract', fn () => $this->contract === null
                ? null
                : (new TradeContractResource($this->contract))->resolve($request)),
            'orders_count' => $this->when(isset($this->orders_count), fn () => (int) $this->orders_count),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function organizationSummary(?object $organization): ?array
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
