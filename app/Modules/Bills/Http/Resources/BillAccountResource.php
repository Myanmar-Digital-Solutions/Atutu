<?php

namespace App\Modules\Bills\Http\Resources;

use App\Modules\Bills\Models\BillAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillAccount */
class BillAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'account_number' => $this->account_number,
            'nickname' => $this->nickname,
            'last_used_at' => optional($this->last_used_at)->toIso8601String(),
            'provider' => $this->whenLoaded('provider', fn () => (new BillProviderResource($this->provider))->resolve($request)),
        ];
    }
}
