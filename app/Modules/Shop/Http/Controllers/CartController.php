<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\CartService;
use App\Modules\Shop\Services\ProductOptionService;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CartController extends Controller
{
    public function index(Request $request, CartService $cart): JsonResponse
    {
        return response()->json($cart->payload($request->user(), $request, $this->fulfillmentType($request)));
    }

    public function store(Request $request, CartService $cart, ProductOptionService $optionService): JsonResponse
    {
        $max = max(1, (int) config('atutu.shop.max_quantity', 99));

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'options' => ['nullable', 'array', 'max:20'],
            'options.*' => ['integer', 'min:1'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.$max],
            'replace' => ['nullable', 'boolean'],
        ]);

        $product = Product::query()
            ->active()
            ->approvedSubmission()
            ->where(function ($query): void {
                $query->whereNull('vendor_id')
                    ->orWhereHas('vendor', fn ($query) => $query->active());
            })
            ->with(['variants', 'vendor', 'optionGroups.options'])
            ->findOrFail($validated['product_id']);

        $this->assertSingleRestaurant($request->user(), $product, $request->boolean('replace'));

        $variant = $this->resolveVariant($product, $validated['product_variant_id'] ?? null);
        $selection = $optionService->resolve($product, $validated['options'] ?? []);
        $optionIds = array_map(fn (array $option): int => (int) $option['id'], $selection['options']);

        if ($product->isDigital()) {
            if (! $product->hasDigitalFile()) {
                throw ValidationException::withMessages([
                    'product_id' => ['This digital product is not available yet.'],
                ]);
            }

            $stock = 1;
        } elseif (! $product->tracksStock()) {
            $stock = $max;
        } else {
            $stock = $variant?->stock_quantity ?? $product->stock_quantity;

            if ($stock < 1) {
                throw ValidationException::withMessages([
                    'product_id' => [$variant === null
                        ? 'This product is out of stock.'
                        : 'This option is out of stock.'],
                ]);
            }
        }

        $item = CartItem::query()->firstOrNew([
            'user_id' => $request->user()->id,
            'product_id' => $product->id,
            'variant_key' => CartItem::keyFor($variant?->id, $optionIds),
        ]);

        $item->product_variant_id = $variant?->id;
        $item->options = $selection['options'] === [] ? null : $selection['options'];

        $desired = (int) ($item->quantity ?? 0) + (int) ($validated['quantity'] ?? 1);
        $desired = $product->isDigital()
            ? 1
            : min($desired, $max, $stock);

        if ($desired < 1) {
            throw ValidationException::withMessages([
                'quantity' => ['This product is out of stock.'],
            ]);
        }

        $item->quantity = $desired;
        $item->save();

        return response()->json($cart->payload($request->user(), $request, $this->fulfillmentType($request)));
    }

    public function update(Request $request, CartItem $cartItem, CartService $cart): JsonResponse
    {
        $this->assertOwner($request->user(), $cartItem);

        $max = max(1, (int) config('atutu.shop.max_quantity', 99));

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:'.$max],
        ]);

        $product = $cartItem->product;
        $variant = $cartItem->variant;

        if ($product === null
            || $product->trashed()
            || ! $product->isOrderable()) {
            throw ValidationException::withMessages([
                'quantity' => ['This product is no longer available.'],
            ]);
        }

        if ($cartItem->product_variant_id !== null
            && ($variant === null || $variant->product_id !== $product->id || ! $variant->is_active)) {
            throw ValidationException::withMessages([
                'quantity' => ['This option is no longer available.'],
            ]);
        }

        if ($product->isDigital()) {
            if (! $product->hasDigitalFile()) {
                throw ValidationException::withMessages([
                    'quantity' => ['This digital product is not available yet.'],
                ]);
            }

            $cartItem->forceFill(['quantity' => 1])->save();

            return response()->json($cart->payload($request->user(), $request, $this->fulfillmentType($request)));
        }

        if ($product->tracksStock()) {
            $stock = $variant?->stock_quantity ?? $product->stock_quantity;

            if ($validated['quantity'] > $stock) {
                throw ValidationException::withMessages([
                    'quantity' => ["Only {$stock} left in stock."],
                ]);
            }
        }

        $cartItem->forceFill(['quantity' => $validated['quantity']])->save();

        return response()->json($cart->payload($request->user(), $request, $this->fulfillmentType($request)));
    }

    public function destroy(Request $request, CartItem $cartItem, CartService $cart): JsonResponse
    {
        $this->assertOwner($request->user(), $cartItem);

        $cartItem->delete();

        return response()->json($cart->payload($request->user(), $request, $this->fulfillmentType($request)));
    }

    public function clear(Request $request, CartService $cart): JsonResponse
    {
        CartItem::query()->where('user_id', $request->user()->id)->delete();

        return response()->json($cart->payload($request->user(), $request, $this->fulfillmentType($request)));
    }

    /**
     * A cart holds food from one restaurant at a time; adding a restaurant item
     * to a mixed cart is rejected unless the caller opts into replacing it.
     */
    private function assertSingleRestaurant(User $user, Product $product, bool $replace): void
    {
        $vendor = $product->vendor;
        $isRestaurant = $vendor !== null && $vendor->isRestaurant();

        $existingVendorIds = CartItem::query()
            ->where('user_id', $user->id)
            ->with('product:id,vendor_id')
            ->get()
            ->map(fn (CartItem $item): ?int => $item->product?->vendor_id)
            ->filter()
            ->unique()
            ->values();

        $existingRestaurant = $existingVendorIds
            ->contains(fn (int $vendorId): bool => Vendor::query()
                ->whereKey($vendorId)
                ->where('vendor_type', Vendor::TYPE_RESTAURANT)
                ->exists());

        if (! $isRestaurant) {
            if ($existingRestaurant) {
                if (! $replace) {
                    throw ValidationException::withMessages([
                        'product_id' => ['Your cart contains restaurant items. Check those out separately or empty the cart first.'],
                    ]);
                }

                CartItem::query()->where('user_id', $user->id)->delete();
            }

            return;
        }

        if ($existingVendorIds->isEmpty()) {
            return;
        }

        if ($existingVendorIds->count() === 1 && $existingVendorIds->first() === $vendor->id) {
            return;
        }

        if ($replace) {
            CartItem::query()->where('user_id', $user->id)->delete();

            return;
        }

        throw ValidationException::withMessages([
            'product_id' => ['Your cart has items from another shop. Start a new restaurant order instead.'],
        ]);
    }

    private function fulfillmentType(Request $request): string
    {
        $type = (string) $request->query('fulfillment_type', Order::FULFILLMENT_DELIVERY);

        return in_array($type, Order::FULFILLMENT_TYPES, true) ? $type : Order::FULFILLMENT_DELIVERY;
    }

    private function resolveVariant(Product $product, ?int $variantId): ?ProductVariant
    {
        if ($product->isDigital()) {
            if ($variantId !== null) {
                throw ValidationException::withMessages([
                    'product_variant_id' => ['This product does not have options.'],
                ]);
            }

            return null;
        }

        if ($variantId === null) {
            if ($product->requiresVariant()) {
                throw ValidationException::withMessages([
                    'product_variant_id' => ['Choose an option for this product.'],
                ]);
            }

            return null;
        }

        $variant = $product->variantFor($variantId);

        if ($variant === null || ! $variant->is_active) {
            throw ValidationException::withMessages([
                'product_variant_id' => ['This option is no longer available.'],
            ]);
        }

        return $variant;
    }

    private function assertOwner(User $user, CartItem $item): void
    {
        if ($item->user_id !== $user->id) {
            abort(404);
        }
    }
}
