<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeOrganization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeContract
 */
class TradeContractResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'type' => $this->type,
            'status' => $this->status,
            'buyer_org_id' => $this->buyer_org_id,
            'seller_org_id' => $this->seller_org_id,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'value' => (int) $this->value,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'terms' => $this->terms,
            'buyer_signer_name' => $this->buyer_signer_name,
            'buyer_signed_at' => optional($this->buyer_signed_at)->toIso8601String(),
            'buyer_signed_by' => $this->buyer_signed_by,
            'seller_signer_name' => $this->seller_signer_name,
            'seller_signed_at' => optional($this->seller_signed_at)->toIso8601String(),
            'seller_signed_by' => $this->seller_signed_by,
            'signature_hash' => $this->signature_hash,
            'file_path' => $this->file_path,
            'is_fully_signed' => $this->isFullySigned(),
            'buyer_org' => $this->whenLoaded('buyerOrg', fn () => $this->organizationSummary($this->buyerOrg)),
            'seller_org' => $this->whenLoaded('sellerOrg', fn () => $this->organizationSummary($this->sellerOrg)),
            'created_by' => $this->created_by,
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
            'country_code' => $organization->country_code,
            'logo_url' => $organization->logo_url,
            'verification_status' => $organization->verification_status,
            'is_verified' => $organization->isVerified(),
        ];
    }
}
