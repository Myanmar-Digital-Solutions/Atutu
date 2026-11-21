<?php

namespace App\Modules\HireMe\Http\Resources;

use App\Modules\HireMe\Models\HireBid;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HireBid
 */
class HireBidResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'service_request_id' => $this->service_request_id,
            'conversation_id' => $this->conversation_id,
            'source' => $this->source,
            'amount' => (int) $this->amount,
            'currency' => $this->currency,
            'eta_minutes' => $this->eta_minutes === null ? null : (int) $this->eta_minutes,
            'message' => $this->message,
            'status' => $this->status,
            'rejected_reason' => $this->rejected_reason,
            'team_id' => $this->team_id,
            'team' => $this->whenLoaded('team', fn () => $this->team === null ? null : [
                'id' => $this->team->id,
                'name' => $this->team->name,
                'slug' => $this->team->slug,
                'profession' => $this->team->profession,
                'avatar_url' => $this->team->avatar_url,
            ]),
            'withdrawn_at' => optional($this->withdrawn_at)->toIso8601String(),
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'responded_at' => optional($this->responded_at)->toIso8601String(),
            'is_mine' => $viewer !== null && $this->professional_id === $viewer->id,
            'professional' => $this->whenLoaded('professional', fn () => $this->professional === null ? null : [
                'id' => $this->professional->id,
                'name' => $this->professional->displayName(),
                'username' => $this->professional->username,
                'avatar_url' => $this->professional->avatar_url,
            ]),
            'profile' => $this->whenLoaded('profile', fn () => $this->profile === null
                ? null
                : (new HireProfileResource($this->profile))->resolve($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
