<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobTeamEarning;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobTeamEarning
 */
class JobTeamEarningResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'bps' => (int) $this->bps,
            'amount' => (int) $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'paid_at' => optional($this->paid_at)->toIso8601String(),
            'wallet_transaction_id' => $this->wallet_transaction_id,
            'team' => $this->whenLoaded('team', fn () => $this->team === null ? null : [
                'id' => $this->team->id,
                'name' => $this->team->name,
                'slug' => $this->team->slug,
            ]),
            'engagement_id' => $this->engagement_id,
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice === null ? null : [
                'id' => $this->invoice->id,
                'number' => $this->invoice->number,
                'currency' => $this->invoice->currency,
                'total' => (int) $this->invoice->total,
            ]),
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->displayName(),
                'avatar_url' => $this->user->avatar_url,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
