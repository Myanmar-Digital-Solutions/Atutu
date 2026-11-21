<?php

namespace App\Modules\Delivery\Http\Resources;

use App\Modules\Delivery\Models\Delivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Delivery */
class DeliveryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payment = collect(config('delivery.payment_methods', []))->firstWhere('key', $this->payment_method);

        return [
            'id' => $this->id,
            'code' => $this->code,
            'courier_partner_id' => $this->courier_partner_id,
            'courier' => $this->courier,
            'courier_name' => $this->courier_name,
            'driver_name' => $this->driver_name,
            'driver_phone' => $this->driver_phone,
            'service' => $this->service,
            'service_label' => $this->service_label,
            'status' => $this->status,
            'status_label' => Delivery::STATUSES[$this->status] ?? null,
            'is_active' => $this->isActive(),
            'is_trackable' => in_array($this->status, Delivery::TRACKABLE_STATUSES, true),
            'can_cancel' => $this->canCancel(),
            'can_reschedule' => $this->canReschedule(),
            'can_rate' => $this->canRate(),
            'next_actions' => $this->nextActions(),
            'driver' => $this->relationLoaded('driver') && ($this->driver !== null || $this->driver_name !== null)
                ? [
                    'id' => $this->driver?->id,
                    'name' => $this->driver_name ?: $this->driver?->displayName(),
                    'phone' => $this->driver_phone ?: $this->driver?->phone,
                ]
                : null,
            'pickup' => [
                'name' => $this->pickup_name,
                'phone' => $this->pickup_phone,
                'address' => $this->pickup_address,
                'latitude' => $this->pickup_lat,
                'longitude' => $this->pickup_lng,
            ],
            'dropoff' => [
                'name' => $this->dropoff_name,
                'phone' => $this->dropoff_phone,
                'address' => $this->dropoff_address,
                'latitude' => $this->dropoff_lat,
                'longitude' => $this->dropoff_lng,
            ],
            'parcel' => [
                'type' => $this->parcel_type,
                'size' => $this->size,
                'weight_kg' => (float) $this->weight_kg,
                'declared_value' => (int) $this->declared_value,
                'notes' => $this->notes,
            ],
            'distance_km' => (float) $this->distance_km,
            'fee' => (int) $this->fee,
            'currency' => $this->currency,
            'payment_method' => $this->payment_method,
            'payment_method_label' => $payment !== null ? $payment['label'] : $this->payment_method,
            'cod' => [
                'amount' => (int) ($this->cod_amount ?? 0),
                'collected' => $this->cod_collected_at !== null,
                'collected_at' => $this->cod_collected_at?->toIso8601String(),
            ],
            'stops' => DeliveryStopResource::collection($this->whenLoaded('stops')),
            'next_stop' => $this->whenLoaded('stops', function (): ?array {
                $stop = $this->stops->first(fn ($stop) => ! $stop->isDeparted());

                return $stop === null ? null : [
                    'id' => $stop->id,
                    'position' => $stop->position,
                    'address' => $stop->address,
                    'status' => $stop->status,
                    'status_label' => $stop->statusLabel(),
                ];
            }),
            'warehouse_slot' => $this->whenLoaded('warehouseSlot', fn () => $this->warehouseSlot === null ? null : [
                'id' => $this->warehouseSlot->id,
                'starts_at' => $this->warehouseSlot->starts_at?->toIso8601String(),
                'ends_at' => $this->warehouseSlot->ends_at?->toIso8601String(),
                'label' => $this->warehouseSlot->starts_at
                    ? $this->warehouseSlot->starts_at->format('D, M j').' · '.$this->warehouseSlot->starts_at->format('H:i').'–'.$this->warehouseSlot->ends_at?->format('H:i')
                    : null,
            ]),
            'receipt' => [
                'status' => $this->receipt_status,
                'status_label' => $this->receiptStatusLabel(),
                'condition' => $this->receipt_condition,
                'condition_label' => $this->receipt_condition
                    ? (Delivery::RECEIPT_CONDITIONS[$this->receipt_condition] ?? null)
                    : null,
                'received_by' => $this->received_by,
                'note' => $this->receipt_note,
                'received_at' => $this->received_at?->toIso8601String(),
                'can_confirm' => $this->canConfirmReceipt(),
            ],
            'location' => [
                'latitude' => $this->current_lat,
                'longitude' => $this->current_lng,
                'updated_at' => $this->location_updated_at?->toIso8601String(),
                'stale' => $this->location_updated_at === null
                    || $this->location_updated_at->lt(now()->subSeconds(max(30, (int) config('delivery.tracking.stale_after_seconds', 300)))),
            ],
            'proof' => [
                'recipient_name' => $this->recipient_name,
                'notes' => $this->pod_notes,
                'latitude' => $this->pod_lat,
                'longitude' => $this->pod_lng,
                'photos' => DeliveryProofResource::collection($this->whenLoaded('proofs')),
            ],
            'rating' => [
                'score' => $this->rating,
                'note' => $this->rating_note,
                'rated_at' => $this->rated_at?->toIso8601String(),
            ],
            'failure_reason' => $this->failure_reason,
            'estimated_delivery_at' => $this->estimated_delivery_at?->toIso8601String(),
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'picked_up_at' => $this->picked_up_at?->toIso8601String(),
            'in_transit_at' => $this->in_transit_at?->toIso8601String(),
            'arrived_at' => $this->arrived_at?->toIso8601String(),
            'delayed_at' => $this->delayed_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'failed_at' => $this->failed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'events' => DeliveryEventResource::collection($this->whenLoaded('events')),
            'track_points' => DeliveryTrackPointResource::collection($this->whenLoaded('trackPoints')),
            'courier_partner' => $this->whenLoaded(
                'courierPartner',
                fn () => $this->courierPartner === null ? null : [
                    'id' => $this->courierPartner->id,
                    'name' => $this->courierPartner->name,
                    'phone' => $this->courierPartner->phone,
                    'color' => $this->courierPartner->color,
                ],
            ),
        ];
    }

    /**
     * @return list<string>
     */
    private function nextActions(): array
    {
        return match ($this->status) {
            Delivery::STATUS_CONFIRMED => ['accept', 'reject', 'reschedule', 'cancel'],
            Delivery::STATUS_ASSIGNED => ['pickup', 'reject', 'reschedule', 'cancel'],
            Delivery::STATUS_PICKED_UP => ['transit', 'arrive', 'delay', 'fail'],
            Delivery::STATUS_IN_TRANSIT => ['arrive', 'delay', 'fail'],
            Delivery::STATUS_OUT_FOR_DELIVERY => ['deliver', 'delay', 'fail'],
            Delivery::STATUS_DELIVERED => $this->canRate() ? ['rate'] : [],
            default => [],
        };
    }
}
