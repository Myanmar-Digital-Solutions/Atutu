<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Models\WishlistItem;
use App\Modules\Shop\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class WishlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $items = WishlistItem::query()
            ->where('user_id', $request->user()->id)
            ->with([
                'product.category',
                'product.vendor',
                'product.variants',
                'product.images',
                'variant',
            ])
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $items
                ->filter(fn (WishlistItem $item): bool => $item->product !== null
                    && ! $item->product->trashed()
                    && $item->product->is_active
                    && ($item->product->vendor === null || $item->product->vendor->isActive()))
                ->map(fn (WishlistItem $item): array => $this->payload($item, $request))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
        ]);

        $product = Product::query()
            ->active()
            ->where(function ($query): void {
                $query->whereNull('vendor_id')
                    ->orWhereHas('vendor', fn ($query) => $query->active());
            })
            ->with('variants')
            ->findOrFail($validated['product_id']);

        $variant = $this->resolveVariant($product, $validated['product_variant_id'] ?? null);
        $key = $variant === null ? '' : (string) $variant->id;

        $item = WishlistItem::query()->firstOrCreate(
            [
                'user_id' => $request->user()->id,
                'product_id' => $product->id,
                'variant_key' => $key,
            ],
            ['product_variant_id' => $variant?->id],
        );

        $item->load(['product.category', 'product.vendor', 'product.variants', 'product.images', 'variant']);

        return response()->json($this->payload($item, $request), $item->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, Product $product): Response
    {
        $validated = $request->validate([
            'variant' => ['nullable', 'integer', 'min:1'],
        ]);

        WishlistItem::query()
            ->where('user_id', $request->user()->id)
            ->where('product_id', $product->id)
            ->where('variant_key', isset($validated['variant']) ? (string) $validated['variant'] : '')
            ->delete();

        return response()->noContent();
    }

    public function moveToCart(Request $request, Product $product, CartService $cart): JsonResponse
    {
        $validated = $request->validate([
            'variant' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.max(1, (int) config('atutu.shop.max_quantity', 99))],
            'product_variant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $variantId = $validated['product_variant_id'] ?? $validated['variant'] ?? null;
        $key = $variantId === null ? '' : (string) $variantId;

        $item = WishlistItem::query()
            ->where('user_id', $request->user()->id)
            ->where('product_id', $product->id)
            ->where('variant_key', $key)
            ->first();

        if ($item === null) {
            abort(404);
        }

        $product->load(['variants', 'vendor']);

        $variant = $variantId === null ? null : $product->variantFor((int) $variantId);

        if ($product->trashed()
            || ! $product->is_active
            || ($product->vendor !== null && ! $product->vendor->isActive())) {
            throw ValidationException::withMessages([
                'product_id' => ['This product is no longer available.'],
            ]);
        }

        if ($variantId !== null && ($variant === null || ! $variant->is_active)) {
            throw ValidationException::withMessages([
                'variant' => ['This option is no longer available.'],
            ]);
        }

        if ($variant === null && ! $product->isDigital() && $product->requiresVariant()) {
            throw ValidationException::withMessages([
                'variant' => ['Choose an option for this product.'],
            ]);
        }

        if ($product->isDigital() && ! $product->hasDigitalFile()) {
            throw ValidationException::withMessages([
                'product_id' => ['This digital product is not available yet.'],
            ]);
        }

        $stock = $product->isDigital() ? 1 : ($variant?->stock_quantity ?? $product->stock_quantity);

        if ($stock < 1) {
            throw ValidationException::withMessages([
                'quantity' => [$variant === null
                    ? 'This product is out of stock.'
                    : 'This option is out of stock.'],
            ]);
        }

        $max = max(1, (int) config('atutu.shop.max_quantity', 99));

        $cartItem = CartItem::query()->firstOrNew([
            'user_id' => $request->user()->id,
            'product_id' => $product->id,
            'variant_key' => $key,
        ]);

        $cartItem->product_variant_id = $variant?->id;

        $desired = (int) ($cartItem->quantity ?? 0) + (int) ($validated['quantity'] ?? 1);
        $cartItem->quantity = $product->isDigital() ? 1 : min($desired, $max, $stock);
        $cartItem->save();

        $item->delete();

        return response()->json($cart->payload($request->user(), $request));
    }

    public function clear(Request $request): Response
    {
        WishlistItem::query()->where('user_id', $request->user()->id)->delete();

        return response()->noContent();
    }

    private function resolveVariant(Product $product, ?int $variantId): ?ProductVariant
    {
        if ($variantId === null) {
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

    /**
     * @return array<string, mixed>
     */
    private function payload(WishlistItem $item, Request $request): array
    {
        $variant = $item->variant;

        return [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id,
            'variant_key' => (string) $item->variant_key,
            'variant' => $variant === null ? null : [
                'id' => $variant->id,
                'name' => $variant->name,
                'options' => $variant->options ?? [],
                'price' => $variant->effectivePrice(),
                'stock_quantity' => $variant->stock_quantity,
                'in_stock' => $variant->inStock(),
            ],
            'product' => $item->product === null
                ? null
                : (new ProductResource($item->product))->resolve($request),
            'added_at' => optional($item->created_at)->toIso8601String(),
        ];
    }
}
