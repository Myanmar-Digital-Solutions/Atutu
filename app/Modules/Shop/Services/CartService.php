<?php

namespace App\Modules\Shop\Services;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class CartService
{
    public function __construct(private readonly PricingService $pricing) {}

    /**
     * @return array{items: Collection<int, CartItem>, subtotal: int, item_count: int, shipping_fee: int, shipping: list<array<string, mixed>>, free_shipping: bool, total: int, available: bool, fulfillment_type: string, restaurant: ?array<string, mixed>}
     */
    public function summary(User $user, string $fulfillmentType = Order::FULFILLMENT_DELIVERY): array
    {
        $items = CartItem::query()
            ->where('user_id', $user->id)
            ->with([
                'product.category',
                'product.vendor.businesses',
                'product.variants',
                'product.optionGroups.options',
                'variant',
            ])
            ->orderByDesc('id')
            ->get();

        $subtotal = 0;
        $itemCount = 0;
        $available = true;
        $lines = [];
        $restaurant = null;

        foreach ($items as $item) {
            if (! $item->isAvailable()) {
                $available = false;
            }

            $lineTotal = $item->lineTotal();
            $lines[] = ['product' => $item->product, 'line_total' => $lineTotal];
            $subtotal += $lineTotal;
            $itemCount += $item->quantity;

            $vendor = $item->product?->vendor;

            if ($restaurant === null && $vendor !== null && $vendor->isRestaurant()) {
                $restaurant = $vendor;
            }
        }

        if ($restaurant !== null && $fulfillmentType === Order::FULFILLMENT_PICKUP && $restaurant->pickup_enabled === false) {
            $fulfillmentType = Order::FULFILLMENT_DELIVERY;
        }

        if ($restaurant !== null && $fulfillmentType === Order::FULFILLMENT_DELIVERY && $restaurant->delivery_enabled === false) {
            $fulfillmentType = Order::FULFILLMENT_PICKUP;
        }

        $membershipFreeShipping = $this->pricing->memberFreeShipping($user);
        $shipping = $this->pricing->shippingForLines($lines, $membershipFreeShipping, $fulfillmentType);

        return [
            'items' => $items,
            'subtotal' => $subtotal,
            'item_count' => $itemCount,
            'shipping_fee' => $shipping['shipping_fee'],
            'shipping' => $shipping['shipping'],
            'free_shipping' => $membershipFreeShipping,
            'total' => $subtotal + $shipping['shipping_fee'],
            'available' => $available,
            'fulfillment_type' => $fulfillmentType,
            'restaurant' => $restaurant === null ? null : $this->restaurantPayload($restaurant, $subtotal),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(User $user, Request $request, string $fulfillmentType = Order::FULFILLMENT_DELIVERY): array
    {
        $summary = $this->summary($user, $fulfillmentType);

        return [
            'items' => $summary['items']
                ->map(function (CartItem $item) use ($request): array {
                    $product = $item->product;
                    $variant = $item->variant;

                    return [
                        'id' => $item->id,
                        'quantity' => $item->quantity,
                        'product_variant_id' => $item->product_variant_id,
                        'variant_key' => (string) $item->variant_key,
                        'variant' => $variant === null ? null : [
                            'id' => $variant->id,
                            'name' => $variant->name,
                            'options' => $variant->options ?? [],
                            'sku' => $variant->sku,
                            'price' => $variant->effectivePrice(),
                            'image_url' => $variant->image_url,
                        ],
                        'unit_price' => $item->unitPrice(),
                        'line_total' => $item->lineTotal(),
                        'options' => $item->selectedOptions(),
                        'options_total' => $item->optionsTotal(),
                        'option_label' => ProductOptionService::optionLabel($item->selectedOptions()),
                        'available' => $item->isAvailable(),
                        'stock_quantity' => $product === null || $product->isDigital() || ! $product->tracksStock()
                            ? null
                            : $item->availableStock(),
                        'product' => $product === null
                            ? null
                            : (new ProductResource($product))->resolve($request),
                    ];
                })
                ->values()
                ->all(),
            'item_count' => $summary['item_count'],
            'subtotal' => $summary['subtotal'],
            'shipping_fee' => $summary['shipping_fee'],
            'shipping' => $summary['shipping'],
            'free_shipping' => $summary['free_shipping'],
            'total' => $summary['total'],
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
            'available' => $summary['available'],
            'fulfillment_type' => $summary['fulfillment_type'],
            'restaurant' => $summary['restaurant'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function restaurantPayload(Vendor $vendor, int $subtotal): array
    {
        $business = $vendor->businesses->first(
            fn ($business): bool => $business->is_active && $business->category === Business::CATEGORY_RESTAURANT,
        );

        $openNow = $business === null || $business->opening_hours === null || $business->isOpenNow();
        $minimum = (int) $vendor->min_order_amount;
        $shippingFee = $vendor->effectiveShippingFee();
        $threshold = $vendor->free_shipping_threshold === null ? null : (int) $vendor->free_shipping_threshold;

        return [
            'id' => $vendor->id,
            'name' => $vendor->name,
            'slug' => $vendor->slug,
            'business_id' => $business?->id,
            'cuisines' => $vendor->cuisineList(),
            'is_open' => $openNow && $vendor->canAcceptOrders(),
            'accepts_orders' => $vendor->canAcceptOrders(),
            'opening_hours_today' => $business?->todayHours(),
            'preparation_minutes' => (int) ($vendor->preparation_minutes ?? 20),
            'delivery_minutes' => $vendor->estimatedDeliveryMinutes(),
            'min_order_amount' => $minimum,
            'meets_min_order' => $minimum <= 0 || $subtotal >= $minimum,
            'pickup_enabled' => $vendor->pickup_enabled !== false,
            'delivery_enabled' => $vendor->delivery_enabled !== false,
            'shipping_fee' => $shippingFee,
            'free_delivery_threshold' => $threshold,
            'amount_to_free_delivery' => $threshold === null ? null : max(0, $threshold - $subtotal),
        ];
    }
}
