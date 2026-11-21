<?php

namespace App\Modules\Cinema\Http\Resources;

use App\Modules\Cinema\Models\CinemaOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CinemaOrder
 */
class CinemaOrderResource extends JsonResource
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
            'subtotal' => (int) $this->subtotal,
            'service_fee' => (int) $this->service_fee,
            'total' => (int) $this->total,
            'currency' => (string) $this->currency,
            'refund_amount' => (int) $this->refund_amount,
            'seats' => $this->seatList(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'can_cancel' => $this->canBeCancelled(),
            'showtime' => new CinemaShowtimeResource($this->whenLoaded('showtime')),
            'tickets' => CinemaTicketResource::collection($this->whenLoaded('tickets')),
            'buyer' => $this->whenLoaded('buyer', fn () => [
                'id' => $this->buyer?->id,
                'name' => $this->buyer?->name,
                'email' => $this->buyer?->email,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return list<string>
     */
    private function seatList(): array
    {
        if (! $this->relationLoaded('tickets')) {
            return [];
        }

        return $this->tickets
            ->pluck('seat')
            ->filter()
            ->values()
            ->all();
    }
}
