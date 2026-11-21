<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductImage;
use App\Modules\Shop\Models\ProductRoyaltySplit;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Support\DigitalProductStorage;
use App\Modules\Shop\Support\ProductImageStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorProductController extends Controller
{
    public function __construct(private readonly BusinessAccountService $accounts) {}

    public function index(Request $request): JsonResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 50);

        $query = Product::query()
            ->where('vendor_id', $vendor->id)
            ->with([
                'category',
                'vendor',
                'variants',
                'images',
                'optionGroups.options',
                'publisher:id,name,slug,logo_url',
                'royaltySplits.user:id,name',
                'royaltySplits.publisher:id,name',
            ])
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $products = $query->limit($limit + 1)->get();
        $hasMore = $products->count() > $limit;

        $subscription = $this->accounts->currentSubscription($vendor);
        $entitlements = $this->accounts->entitlements($vendor, $subscription);
        $usage = $this->accounts->usage($vendor, $entitlements);

        return response()->json([
            'data' => $products
                ->take($limit)
                ->map(fn (Product $product) => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'limits' => [
                'plan' => $subscription?->plan?->name,
                'verified_badge' => (bool) $entitlements['verified_badge'],
                'analytics' => (bool) $entitlements['analytics'],
                'products' => (int) $usage['products'],
                'max_products' => $usage['max_products'],
                'remaining' => $usage['max_products'] === null
                    ? null
                    : max(0, (int) $usage['max_products'] - (int) $usage['products']),
                'can_add_product' => $usage['max_products'] === null
                    || (int) $usage['products'] < (int) $usage['max_products'],
            ],
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->accounts->assertCanAddProduct($vendor);

        $validated = $this->validated($request);
        $validated['vendor_id'] = $vendor->id;
        $validated['slug'] = $this->uniqueSlug($validated['name']);
        $validated['currency'] = strtoupper($validated['currency'] ?? config('atutu.shop.currency', 'MMK'));
        $validated['is_active'] = (bool) ($validated['is_active'] ?? true);
        $validated['product_type'] = $validated['product_type'] ?? Product::TYPE_PHYSICAL;
        $validated['condition'] = $validated['condition'] ?? Product::CONDITION_NEW;
        $validated['stock_quantity'] = $validated['product_type'] === Product::TYPE_PHYSICAL
            ? (int) ($validated['stock_quantity'] ?? 0)
            : 0;
        $validated['track_stock'] = (bool) ($validated['track_stock'] ?? ! $vendor->isRestaurant());

        if (! isset($validated['sale_price']) || $validated['sale_price'] === null) {
            $validated['sale_ends_at'] = null;
        }

        if ($validated['product_type'] !== Product::TYPE_MUSIC) {
            $validated['album_title'] = null;
            $validated['track_number'] = null;
            $validated['release_date'] = null;
        }

        $product = Product::query()->create($validated);

        $audit->log('vendor.product_created', $request->user(), $product, [
            'name' => $product->name,
            'price' => $product->price,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor', 'variants', 'images', 'optionGroups.options'])))->resolve($request),
            201,
        );
    }

    public function update(Request $request, Product $product, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $validated = $this->validated($request, $product);
        $validated['currency'] = strtoupper($validated['currency'] ?? $product->currency);
        $validated['is_active'] = (bool) ($validated['is_active'] ?? $product->is_active);
        $validated['product_type'] = $validated['product_type'] ?? $product->product_type;
        $validated['stock_quantity'] = $validated['product_type'] === Product::TYPE_PHYSICAL
            ? (int) ($validated['stock_quantity'] ?? $product->stock_quantity)
            : 0;
        $validated['track_stock'] = (bool) ($validated['track_stock'] ?? $product->track_stock);

        if (array_key_exists('sale_price', $validated) && $validated['sale_price'] === null) {
            $validated['sale_ends_at'] = null;
        }

        if ($validated['product_type'] !== Product::TYPE_MUSIC) {
            $validated['album_title'] = null;
            $validated['track_number'] = null;
            $validated['release_date'] = null;
        }

        if ($validated['product_type'] !== Product::TYPE_EBOOK) {
            $validated['publisher_id'] = null;
        }

        $product->fill($validated)->save();

        if ($product->product_type !== Product::TYPE_EBOOK) {
            ProductRoyaltySplit::query()->where('product_id', $product->id)->delete();
        }

        $audit->log('vendor.product_updated', $request->user(), $product, [
            'name' => $product->name,
            'price' => $product->price,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor', 'variants', 'images', 'optionGroups.options'])))->resolve($request),
        );
    }

    public function destroy(Request $request, Product $product, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $product->delete();

        $audit->log('vendor.product_deleted', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return response()->json(null, 204);
    }

    public function uploadFile(
        Request $request,
        Product $product,
        DigitalProductStorage $storage,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        if (! $product->isDigital()) {
            throw ValidationException::withMessages([
                'file' => ['Only music and book products accept a digital file.'],
            ]);
        }

        $request->validate([
            'file' => $this->digitalFileRules($product),
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);

        $stored = $storage->store($request->file('file'), $product);
        $previous = $product->digital_path;

        $product->forceFill([
            'digital_path' => $stored['path'],
            'digital_file_name' => $stored['name'],
            'digital_mime' => $stored['mime'],
            'digital_size' => $stored['size'],
            'duration_seconds' => $product->isMusic()
                ? ($request->integer('duration_seconds') ?: null)
                : null,
        ])->save();

        if ($previous !== null && $previous !== $stored['path']) {
            $storage->delete($previous);
        }

        $audit->log('vendor.product_file_uploaded', $request->user(), $product, [
            'name' => $product->name,
            'type' => $product->product_type,
            'size' => $stored['size'],
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor'])))->resolve($request),
        );
    }

    public function uploadPreview(
        Request $request,
        Product $product,
        DigitalProductStorage $storage,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        if (! $product->isMusic()) {
            throw ValidationException::withMessages([
                'preview' => ['Only music tracks accept a preview clip.'],
            ]);
        }

        $maxKb = max(1024, (int) config('atutu.music.preview_max_kb', 10240));

        $request->validate([
            'preview' => ['required', 'file', 'max:'.$maxKb, 'mimes:mp3'],
        ]);

        $stored = $storage->storePreview($request->file('preview'), $product);
        $previous = $product->preview_path;

        $product->forceFill([
            'preview_path' => $stored['path'],
            'preview_mime' => $stored['mime'],
            'preview_size' => $stored['size'],
        ])->save();

        if ($previous !== null && $previous !== $stored['path']) {
            $storage->delete($previous);
        }

        $audit->log('vendor.product_preview_uploaded', $request->user(), $product, [
            'name' => $product->name,
            'size' => $stored['size'],
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor'])))->resolve($request),
        );
    }

    public function deletePreview(
        Request $request,
        Product $product,
        DigitalProductStorage $storage,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $storage->delete($product->preview_path);

        $product->forceFill([
            'preview_path' => null,
            'preview_mime' => null,
            'preview_size' => null,
        ])->save();

        $audit->log('vendor.product_preview_removed', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor'])))->resolve($request),
        );
    }

    public function deleteFile(
        Request $request,
        Product $product,
        DigitalProductStorage $storage,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $storage->delete($product->digital_path);

        $product->forceFill([
            'digital_path' => null,
            'digital_file_name' => null,
            'digital_mime' => null,
            'digital_size' => null,
            'duration_seconds' => null,
        ])->save();

        $audit->log('vendor.product_file_removed', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor'])))->resolve($request),
        );
    }

    public function uploadImage(
        Request $request,
        Product $product,
        AuditLogger $audit,
        ProductImageStorage $images,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.ProductImageStorage::MAX_KB],
        ]);

        $previous = $product->image_url;

        $product->forceFill([
            'image_url' => $images->store($request->file('image'), $product),
        ])->save();

        $images->delete($previous);

        $audit->log('vendor.product_image_uploaded', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor'])))->resolve($request),
        );
    }

    public function deleteImage(
        Request $request,
        Product $product,
        AuditLogger $audit,
        ProductImageStorage $images,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $previous = $product->image_url;

        $product->forceFill(['image_url' => null])->save();

        $images->delete($previous);

        $audit->log('vendor.product_image_removed', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor'])))->resolve($request),
        );
    }

    public function storeVariant(Request $request, Product $product, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        if ($product->isDigital()) {
            throw ValidationException::withMessages([
                'product_id' => ['Digital products do not have options.'],
            ]);
        }

        $validated = $this->validatedVariant($request, $product);
        $validated['product_id'] = $product->id;
        $validated['position'] = $validated['position']
            ?? (int) $product->variants()->max('position') + 1;

        $variant = ProductVariant::query()->create($validated);

        $audit->log('vendor.product_variant_created', $request->user(), $product, [
            'variant_id' => $variant->id,
            'name' => $variant->name,
        ]);

        return response()->json($this->variantPayload($variant), 201);
    }

    public function updateVariant(
        Request $request,
        Product $product,
        ProductVariant $variant,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);
        $this->assertVariantOwner($product, $variant);

        $validated = $this->validatedVariant($request, $product, $variant);
        $variant->fill($validated)->save();

        $audit->log('vendor.product_variant_updated', $request->user(), $product, [
            'variant_id' => $variant->id,
            'name' => $variant->name,
        ]);

        return response()->json($this->variantPayload($variant));
    }

    public function destroyVariant(
        Request $request,
        Product $product,
        ProductVariant $variant,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);
        $this->assertVariantOwner($product, $variant);

        $variant->delete();

        $audit->log('vendor.product_variant_deleted', $request->user(), $product, [
            'variant_id' => $variant->id,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor', 'variants', 'images', 'optionGroups.options'])))->resolve($request),
        );
    }

    public function uploadGalleryImage(
        Request $request,
        Product $product,
        AuditLogger $audit,
        ProductImageStorage $images,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.ProductImageStorage::MAX_KB],
            'alt' => ['nullable', 'string', 'max:200'],
        ]);

        $url = $images->store($request->file('image'), $product);

        $image = $product->images()->create([
            'url' => $url,
            'alt' => $request->input('alt'),
            'position' => (int) $product->images()->max('position') + 1,
        ]);

        if ($product->image_url === null) {
            $product->forceFill(['image_url' => $image->url])->save();
        }

        $audit->log('vendor.product_gallery_image_added', $request->user(), $product, [
            'image_id' => $image->id,
        ]);

        return response()->json([
            'id' => $image->id,
            'url' => $image->url,
            'alt' => $image->alt,
            'position' => $image->position,
        ], 201);
    }

    public function deleteGalleryImage(
        Request $request,
        Product $product,
        ProductImage $image,
        AuditLogger $audit,
        ProductImageStorage $images,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        if ($image->product_id !== $product->id) {
            abort(404);
        }

        $wasCover = $product->image_url === $image->url;
        $images->delete($image->url);
        $image->delete();

        if ($wasCover) {
            $next = $product->images()->first();
            $product->forceFill(['image_url' => $next?->url])->save();
        }

        $audit->log('vendor.product_gallery_image_removed', $request->user(), $product, [
            'image_id' => $image->id,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'vendor', 'variants', 'images', 'optionGroups.options'])))->resolve($request),
        );
    }

    /**
     * @return list<string>
     */
    private function digitalFileRules(Product $product): array
    {
        $maxKb = max(1024, (int) config('atutu.shop.digital_max_kb', 102400));
        $mimes = $product->isMusic() ? 'mp3' : 'pdf,epub';

        return ['required', 'file', 'max:'.$maxKb, 'mimes:'.$mimes];
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if ($vendor->isPending()) {
            abort(403, 'Your seller application is still under review.');
        }

        if ($vendor->isRejected()) {
            abort(403, 'Your seller application was rejected. Update it and resubmit.');
        }

        if (! $vendor->isActive()) {
            abort(403, 'Your shop is suspended. Contact support.');
        }

        return $vendor;
    }

    private function assertOwner(Vendor $vendor, Product $product): void
    {
        if ($product->vendor_id !== $vendor->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Product $product = null): array
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'shop_category_id' => ['nullable', 'integer', 'exists:shop_categories,id'],
            'item_id' => ['nullable', 'integer', 'exists:market_price_items,id'],
            'publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'sku' => [
                'nullable',
                'string',
                'max:80',
                Rule::unique('products', 'sku')->ignore($product?->id),
            ],
            'product_type' => ['nullable', Rule::in(Product::TYPES)],
            'price' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'sale_price' => ['nullable', 'integer', 'min:0', 'max:1000000000', 'lt:price'],
            'sale_ends_at' => ['nullable', 'date'],
            'currency' => ['nullable', 'string', 'size:3'],
            'stock_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'track_stock' => ['nullable', 'boolean'],
            'preparation_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'calories' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'dietary_tags' => ['nullable', 'array', 'max:10'],
            'dietary_tags.*' => ['string', 'max:40'],
            'brand' => ['nullable', 'string', 'max:120'],
            'album_title' => ['nullable', 'string', 'max:160'],
            'track_number' => ['nullable', 'integer', 'min:1', 'max:999'],
            'release_date' => ['nullable', 'date'],
            'condition' => ['nullable', Rule::in(Product::CONDITIONS)],
            'weight_grams' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'width_cm' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'height_cm' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'length_cm' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'tags' => ['nullable', 'array', 'max:12'],
            'tags.*' => ['string', 'max:30'],
            'warranty_info' => ['nullable', 'string', 'max:255'],
            'return_policy' => ['nullable', 'string', 'max:500'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (isset($validated['shop_category_id'])) {
            $this->assertCategoryForVendor($vendor, (int) $validated['shop_category_id']);
        }

        $validated['item_id'] = $validated['item_id'] ?? null;

        if (! empty($validated['publisher_id'])) {
            $type = $validated['product_type'] ?? $product?->product_type ?? Product::TYPE_PHYSICAL;
            $publisher = Publisher::query()->find((int) $validated['publisher_id']);

            if ($type !== Product::TYPE_EBOOK) {
                throw ValidationException::withMessages([
                    'publisher_id' => ['Only eBook products can be linked to a publisher.'],
                ]);
            }

            if ($publisher === null || ! $publisher->isActive()) {
                throw ValidationException::withMessages([
                    'publisher_id' => ['Choose an active publisher.'],
                ]);
            }
        }

        return $validated;
    }

    private function assertCategoryForVendor(Vendor $vendor, int $categoryId): void
    {
        $allowed = \App\Modules\Shop\Models\ShopCategory::query()
            ->whereKey($categoryId)
            ->where(fn ($query) => $query
                ->whereNull('vendor_id')
                ->orWhere('vendor_id', $vendor->id))
            ->exists();

        if (! $allowed) {
            throw ValidationException::withMessages([
                'shop_category_id' => ['Choose a category that belongs to your menu.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedVariant(
        Request $request,
        Product $product,
        ?ProductVariant $variant = null,
    ): array {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'options' => ['nullable', 'array', 'max:12'],
            'options.*' => ['string', 'max:60'],
            'sku' => ['nullable', 'string', 'max:80'],
            'price' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'sale_price' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'sale_ends_at' => ['nullable', 'date'],
            'stock_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        $basePrice = (int) ($validated['price'] ?? $variant?->price ?? $product->price);

        if (isset($validated['sale_price'])
            && $validated['sale_price'] !== null
            && (int) $validated['sale_price'] >= $basePrice) {
            throw ValidationException::withMessages([
                'sale_price' => ['The sale price must be lower than the regular price.'],
            ]);
        }

        if (array_key_exists('sale_price', $validated) && $validated['sale_price'] === null) {
            $validated['sale_ends_at'] = null;
        }

        return $validated;
    }

    private function assertVariantOwner(Product $product, ProductVariant $variant): void
    {
        if ($variant->product_id !== $product->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function variantPayload(ProductVariant $variant): array
    {
        return [
            'id' => $variant->id,
            'product_id' => $variant->product_id,
            'name' => $variant->name,
            'options' => $variant->options ?? [],
            'sku' => $variant->sku,
            'price' => $variant->basePrice(),
            'sale_price' => $variant->sale_price,
            'effective_price' => $variant->effectivePrice(),
            'on_sale' => $variant->isOnSale(),
            'stock_quantity' => $variant->stock_quantity,
            'in_stock' => $variant->inStock(),
            'image_url' => $variant->image_url,
            'is_active' => (bool) $variant->is_active,
            'position' => $variant->position,
        ];
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? $base : 'product';
        $slug = $base;
        $suffix = 2;

        while (Product::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
