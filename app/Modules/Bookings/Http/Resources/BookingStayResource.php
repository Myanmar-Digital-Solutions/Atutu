<?php

namespace App\Modules\Bookings\Http\Resources;

use App\Modules\Bookings\Models\BookingStay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingStay
 */
class BookingStayResource extends JsonResource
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
            'check_in' => $this->check_in?->toDateString(),
            'check_out' => $this->check_out?->toDateString(),
            'nights' => (int) $this->nights,
            'rooms' => (int) $this->rooms,
            'guests' => (int) $this->guests,
            'guest_name' => $this->guest_name,
            'guest_phone' => $this->guest_phone,
            'guest_email' => $this->guest_email,
            'special_requests' => $this->special_requests,
            'nightly_rate' => (int) $this->nightly_rate,
            'subtotal' => (int) $this->subtotal,
            'taxes' => (int) $this->taxes,
            'service_fee' => (int) $this->service_fee,
            'total' => (int) $this->total,
            'currency' => (string) $this->currency,
            'cancellation_policy' => $this->cancellation_policy,
            'cancellation_free_hours' => (int) $this->cancellation_free_hours,
            'cancellation_refund_bps' => (int) $this->cancellation_refund_bps,
            'refund_amount' => (int) $this->refund_amount,
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'checked_in_at' => optional($this->checked_in_at)->toIso8601String(),
            'checked_out_at' => optional($this->checked_out_at)->toIso8601String(),
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'can_cancel' => $this->canBeCancelled(),
            'is_refunded' => $this->isRefunded(),
            'property' => new BookingPropertyResource($this->whenLoaded('property')),
            'room_type' => new BookingRoomTypeResource($this->whenLoaded('roomType')),
            'review' => new BookingStayReviewResource($this->whenLoaded('review')),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
