<?php

namespace App\Modules\Tours\Http\Resources;

use App\Modules\Tours\Models\TourBooking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TourBooking
 */
class TourBookingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'participants' => (int) $this->participants,
            'contact_name' => $this->contact_name,
            'contact_phone' => $this->contact_phone,
            'contact_email' => $this->contact_email,
            'notes' => $this->notes,
            'subtotal' => (int) $this->subtotal,
            'service_fee' => (int) $this->service_fee,
            'total' => (int) $this->total,
            'currency' => (string) $this->currency,
            'refund_amount' => (int) $this->refund_amount,
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'can_cancel' => $this->canBeCancelled(),
            'tour' => new TourResource($this->whenLoaded('tour')),
            'departure' => new TourDepartureResource($this->whenLoaded('departure')),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
