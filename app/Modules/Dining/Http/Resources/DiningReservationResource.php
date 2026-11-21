<?php

namespace App\Modules\Dining\Http\Resources;

use App\Modules\Dining\Models\DiningReservation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DiningReservation
 */
class DiningReservationResource extends JsonResource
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
            'reservation_date' => $this->reservation_date?->toDateString(),
            'reservation_time' => $this->reservation_time,
            'party_size' => (int) $this->party_size,
            'guest_name' => $this->guest_name,
            'guest_phone' => $this->guest_phone,
            'guest_email' => $this->guest_email,
            'special_requests' => $this->special_requests,
            'deposit_amount' => (int) $this->deposit_amount,
            'total' => (int) $this->total,
            'currency' => (string) $this->currency,
            'refund_amount' => (int) $this->refund_amount,
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'seated_at' => optional($this->seated_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'can_cancel' => $this->canBeCancelled(),
            'is_refunded' => $this->isRefunded(),
            'venue' => new DiningVenueResource($this->whenLoaded('venue')),
            'table' => $this->whenLoaded('table', fn (): ?array => $this->table === null ? null : [
                'id' => $this->table->id,
                'name' => $this->table->name,
                'capacity' => (int) $this->table->capacity,
                'area' => $this->table->area,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
