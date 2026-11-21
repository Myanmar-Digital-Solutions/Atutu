<?php

namespace App\Modules\Wellness\Http\Resources;

use App\Modules\Wellness\Models\WellnessAppointment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WellnessAppointment
 */
class WellnessAppointmentResource extends JsonResource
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
            'appointment_date' => $this->appointment_date?->toDateString(),
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'guest_name' => $this->guest_name,
            'guest_phone' => $this->guest_phone,
            'guest_email' => $this->guest_email,
            'notes' => $this->notes,
            'price' => (int) $this->price,
            'service_fee' => (int) $this->service_fee,
            'total' => (int) $this->total,
            'currency' => (string) $this->currency,
            'refund_amount' => (int) $this->refund_amount,
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'checked_in_at' => optional($this->checked_in_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'can_cancel' => $this->canBeCancelled(),
            'venue' => new WellnessVenueResource($this->whenLoaded('venue')),
            'service' => $this->whenLoaded('service', fn (): ?array => $this->service === null ? null : [
                'id' => $this->service->id,
                'name' => $this->service->name,
                'type' => $this->service->type,
                'duration_minutes' => (int) $this->service->duration_minutes,
                'price' => (int) $this->service->price,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
