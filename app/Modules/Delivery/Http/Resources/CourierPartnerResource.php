<?php

namespace App\Modules\Delivery\Http\Resources;

use App\Modules\Delivery\Models\CourierPartner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CourierPartner */
class CourierPartnerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $partner = $this->resource;

        return [
            'id' => $partner->id,
            'user_id' => $partner->user_id,
            'vendor_id' => $partner->vendor_id,
            'name' => $partner->name,
            'tagline' => $partner->tagline,
            'phone' => $partner->phone,
            'color' => $partner->color,
            'base_fee' => $partner->base_fee,
            'per_kg' => $partner->per_kg,
            'per_km' => $partner->per_km,
            'status' => $partner->status,
            'status_label' => $partner->statusLabel(),
            'review_note' => $partner->review_note,
            'reviewed_at' => $partner->reviewed_at?->toIso8601String(),
            'is_active' => $partner->status === CourierPartner::STATUS_ACTIVE,
            'deliveries_count' => $this->whenCounted('deliveries'),
            'vendor' => $this->whenLoaded('vendor', fn () => $partner->vendor === null ? null : [
                'id' => $partner->vendor->id,
                'name' => $partner->vendor->name,
                'status' => $partner->vendor->status,
                'is_verified' => (bool) $partner->vendor->is_verified,
            ]),
            'user' => $this->whenLoaded('user', fn () => $partner->user === null ? null : [
                'id' => $partner->user->id,
                'name' => $partner->user->displayName(),
                'phone' => $partner->user->phone,
            ]),
            'created_at' => $partner->created_at?->toIso8601String(),
            'updated_at' => $partner->updated_at?->toIso8601String(),
        ];
    }
}
