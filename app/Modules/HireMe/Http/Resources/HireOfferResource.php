<?php

namespace App\Modules\HireMe\Http\Resources;

use App\Modules\HireMe\Models\HireOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HireOffer
 */
class HireOfferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $serviceRequest = $this->relationLoaded('request') ? $this->request : null;
        $isReceiver = $viewer !== null && $this->receiverId() === $viewer->id;
        $isCreator = $viewer !== null && $this->created_by === $viewer->id;
        $actionable = $this->isActionable() && ($serviceRequest === null || $serviceRequest->isOpen());

        return [
            'id' => $this->id,
            'request_id' => $this->request_id,
            'conversation_id' => $this->conversation_id,
            'message_id' => $this->message_id,
            'offered_by' => $this->offered_by,
            'job_type' => $this->job_type,
            'currency' => $this->currency,
            'price' => (int) $this->price,
            'total_amount' => (int) $this->total_amount,
            'sessions_count' => (int) $this->sessions_count,
            'session_duration_minutes' => $this->session_duration_minutes === null
                ? null
                : (int) $this->session_duration_minutes,
            'estimated_hours' => $this->estimated_hours === null ? null : (float) $this->estimated_hours,
            'max_hours' => $this->max_hours === null ? null : (float) $this->max_hours,
            'recurrence' => $this->recurrence,
            'scheduled_start_at' => optional($this->scheduled_start_at)->toIso8601String(),
            'scheduled_end_at' => optional($this->scheduled_end_at)->toIso8601String(),
            'settlement_plan' => $this->settlement_plan,
            'milestone_size' => $this->milestone_size === null ? null : (int) $this->milestone_size,
            'cancellation_hours' => (int) $this->cancellation_hours,
            'terms' => $this->terms,
            'status' => $this->status,
            'supersedes_offer_id' => $this->supersedes_offer_id,
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'accepted_at' => optional($this->accepted_at)->toIso8601String(),
            'rejected_at' => optional($this->rejected_at)->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'withdrawn_at' => optional($this->withdrawn_at)->toIso8601String(),
            'is_mine' => $isCreator,
            'is_receiver' => $isReceiver,
            'can_accept' => $isReceiver && $actionable,
            'can_reject' => $isReceiver && $actionable,
            'can_withdraw' => $isCreator && $this->isPending(),
            'professional' => $this->whenLoaded('professional', fn () => $this->professional === null ? null : [
                'id' => $this->professional->id,
                'name' => $this->professional->displayName(),
                'username' => $this->professional->username,
                'avatar_url' => $this->professional->avatar_url,
            ]),
            'profile' => $this->whenLoaded('profile', fn () => $this->profile === null
                ? null
                : (new HireProfileResource($this->profile))->resolve($request)),
            'request' => $this->whenLoaded('request', fn () => $this->request === null ? null : [
                'id' => $this->request->id,
                'code' => $this->request->code,
                'title' => $this->request->title,
                'profession' => $this->request->profession,
                'profession_label' => $this->request->professionDefinition?->name_en,
                'profession_label_mm' => $this->request->professionDefinition?->name_mm,
                'profession_icon' => $this->request->professionDefinition?->icon,
                'status' => $this->request->status,
                'customer_id' => $this->request->customer_id,
                'is_escrow' => $this->request->isEscrow(),
            ]),
            'sessions' => $this->whenLoaded('sessions', fn () => $this->sessions
                ->map(fn ($session) => (new HireSessionResource($session))->resolve($request))
                ->values()
                ->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
