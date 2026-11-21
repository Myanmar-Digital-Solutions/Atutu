<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Coupon
 */
class CouponResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $issuer = $this->issuer ?? Coupon::ISSUER_PLATFORM;
        $vendor = $this->relationLoaded('vendor') ? $this->vendor : null;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'issuer' => $issuer,
            'issuer_label' => $issuer === Coupon::ISSUER_VENDOR ? 'Seller coupon' : 'Atutu coupon',
            'type' => $this->type,
            'value' => $this->value,
            'label' => $this->label(),
            'min_subtotal' => $this->min_subtotal,
            'max_discount' => $this->max_discount,
            'applies_to' => $this->applies_to,
            'scope_label' => $this->scopeLabel(),
            'scope_name' => match ($this->applies_to) {
                Coupon::APPLIES_CATEGORY => $this->relationLoaded('category') ? $this->category?->name : null,
                Coupon::APPLIES_PRODUCT => $this->relationLoaded('product') ? $this->product?->name : null,
                Coupon::APPLIES_VENDOR => $vendor instanceof Vendor ? $vendor->name : null,
                default => null,
            },
            'vendor' => $vendor instanceof Vendor ? [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'slug' => $vendor->slug,
            ] : null,
            'per_user_limit' => $this->per_user_limit,
            'usage_limit' => $this->usage_limit,
            'used_count' => $this->used_count,
            'redemptions_count' => $this->when(isset($this->redemptions_count), fn () => (int) $this->redemptions_count),
            'remaining_uses' => $this->remainingUses(),
            'members_only' => (bool) $this->members_only,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'can_redeem' => $this->when(isset($this->can_redeem), fn () => (bool) $this->can_redeem),
            'unavailable_reason' => $this->when(isset($this->unavailable_reason), fn () => $this->unavailable_reason),
            'unavailable_message' => $this->when(isset($this->unavailable_message), fn () => $this->unavailable_message),
            'user_status' => $this->when(isset($this->user_status), fn () => $this->user_status),
            'used_by_you' => $this->when(isset($this->uses_by_user), fn () => (int) $this->uses_by_user),
            'cart_eligible' => $this->when(isset($this->cart_eligible), fn () => (bool) $this->cart_eligible),
            'cart_reason' => $this->when(isset($this->cart_reason), fn () => $this->cart_reason),
        ];
    }
}
