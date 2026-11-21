<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeSignatureRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeSignatureRequest
 */
class TradeSignatureRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'contract_id' => $this->contract_id,
            'provider' => $this->provider,
            'provider_reference' => $this->provider_reference,
            'status' => $this->status,
            'signer_org_id' => $this->signer_org_id,
            'signer_user_id' => $this->signer_user_id,
            'document_hash' => $this->document_hash,
            'signed_at' => optional($this->signed_at)->toIso8601String(),
            'error_message' => $this->error_message,
            'is_settled' => $this->isSettled(),
            'contract' => $this->whenLoaded('contract', fn () => $this->contract === null
                ? null
                : (new TradeContractResource($this->contract))->resolve($request)),
            'signer_org' => $this->whenLoaded('signerOrg', fn () => $this->signerOrg === null
                ? null
                : (new TradeSupplierResource($this->signerOrg))->resolve($request)),
            'signer' => $this->whenLoaded('signerUser', fn () => $this->signerUser === null ? null : [
                'id' => $this->signerUser->id,
                'name' => $this->signerUser->displayName(),
                'email' => $this->signerUser->email,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
