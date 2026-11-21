<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\Shop\Models\ShopReturnEvent;
use App\Modules\Shop\Models\ShopReturnItem;
use App\Modules\Shop\Models\ShopReturnRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ShopReturnRequest
 */
class ShopReturnResource extends JsonResource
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
            'status_label' => $this->statusLabel(),
            'refund_status' => $this->refund_status,
            'refund_amount' => (int) $this->refund_amount,
            'currency' => $this->order?->currency ?? (string) config('atutu.shop.currency', 'MMK'),
            'reason' => $this->reason,
            'description' => $this->description,
            'evidence' => $this->evidence ?? [],
            'tracking_number' => $this->tracking_number,
            'vendor_note' => $this->vendor_note,
            'admin_note' => $this->admin_note,
            'order' => $this->whenLoaded('order', fn () => $this->order === null ? null : [
                'id' => $this->order->id,
                'number' => $this->order->number,
            ]),
            'vendor' => $this->whenLoaded('vendor', fn () => $this->vendor === null ? null : [
                'id' => $this->vendor->id,
                'name' => $this->vendor->name,
                'slug' => $this->vendor->slug,
            ]),
            'items' => $this->whenLoaded('items', fn () => $this->items
                ->map(fn (ShopReturnItem $item) => [
                    'id' => $item->id,
                    'order_item_id' => $item->order_item_id,
                    'name' => $item->orderItem?->name,
                    'variant_name' => $item->orderItem?->variant_name,
                    'quantity' => (int) $item->quantity,
                    'refund_amount' => (int) $item->refund_amount,
                    'unit_price' => (int) ($item->orderItem?->unit_price ?? 0),
                ])
                ->values()
                ->all()),
            'events' => $this->whenLoaded('events', fn () => $this->events
                ->map(fn (ShopReturnEvent $event) => [
                    'status' => $event->status,
                    'note' => $event->note,
                    'actor_id' => $event->actor_id,
                    'created_at' => optional($event->created_at)->toIso8601String(),
                ])
                ->values()
                ->all()),
            'requested_at' => optional($this->requested_at)->toIso8601String(),
            'approved_at' => optional($this->approved_at)->toIso8601String(),
            'rejected_at' => optional($this->rejected_at)->toIso8601String(),
            'shipped_at' => optional($this->shipped_at)->toIso8601String(),
            'received_at' => optional($this->received_at)->toIso8601String(),
            'refunded_at' => optional($this->refunded_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
