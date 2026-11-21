<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\Payments\Http\Resources\PaymentMethodResource;
use App\Modules\Shop\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'fulfillment_type' => $this->fulfillment_type ?? Order::FULFILLMENT_DELIVERY,
            'scheduled_for' => optional($this->scheduled_for)->toIso8601String(),
            'contact_phone' => $this->contact_phone,
            'subtotal' => $this->subtotal,
            'shipping_fee' => $this->shipping_fee,
            'discount_total' => $this->discount_total,
            'membership_discount' => $this->membership_discount,
            'coupon_discount' => $this->coupon_discount,
            'coupon_code' => $this->coupon_code,
            'points_redeemed' => $this->points_redeemed,
            'points_discount' => $this->points_discount,
            'points_earned' => $this->points_earned,
            'discounts' => $this->discount_details ?? [],
            'total' => $this->total,
            'currency' => $this->currency,
            'shipping_address_id' => $this->shipping_address_id,
            'shipping_address' => $this->shipping_address,
            'shipping_details' => $this->shipping_details ?? [],
            'note' => $this->note,
            'can_cancel' => $this->canBeCancelled(),
            'can_pay' => $this->canBePaid(),
            'items' => $this->whenLoaded('items', fn () => OrderItemResource::collection($this->items)->resolve($request)),
            'fulfillments' => $this->whenLoaded('shipments', fn () => $this->shipments
                ->sortBy('id')
                ->map(fn ($shipment) => [
                    'id' => $shipment->id,
                    'vendor_id' => $shipment->vendor_id,
                    'vendor' => $shipment->vendor === null ? null : [
                        'id' => $shipment->vendor->id,
                        'name' => $shipment->vendor->name,
                        'slug' => $shipment->vendor->slug,
                        'logo_url' => $shipment->vendor->logo_url,
                    ],
                    'status' => $shipment->status,
                    'is_restaurant' => $shipment->vendor?->isRestaurant() ?? false,
                    'carrier' => $shipment->carrier,
                    'tracking_number' => $shipment->tracking_number,
                    'note' => $shipment->note,
                    'shipped_at' => optional($shipment->shipped_at)->toIso8601String(),
                    'completed_at' => optional($shipment->completed_at)->toIso8601String(),
                    'accepted_at' => optional($shipment->accepted_at)->toIso8601String(),
                    'preparing_at' => optional($shipment->preparing_at)->toIso8601String(),
                    'ready_at' => optional($shipment->ready_at)->toIso8601String(),
                    'rejected_at' => optional($shipment->rejected_at)->toIso8601String(),
                    'rejection_reason' => $shipment->rejection_reason,
                ])
                ->values()
                ->all()),
            'events' => $this->whenLoaded('events', fn () => $this->events
                ->sortBy('id')
                ->map(fn ($event) => [
                    'status' => $event->status,
                    'note' => $event->note,
                    'created_at' => optional($event->created_at)->toIso8601String(),
                ])
                ->values()
                ->all()),
            'payment_method' => $this->whenLoaded('paymentMethod', fn () => $this->paymentMethod === null
                ? null
                : (new PaymentMethodResource($this->paymentMethod))->resolve($request)),
            'placed_at' => optional($this->placed_at)->toIso8601String(),
            'payment_due_at' => optional($this->payment_due_at)->toIso8601String(),
            'paid_at' => optional($this->paid_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
