<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductRoyaltySplit;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\RoyaltyService;
use App\Modules\Shop\Support\DigitalProductStorage;
use App\Modules\Shop\Support\ProductImageStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lets authors, co-authors, translators, editors, illustrators and publishers
 * publish eBooks for royalties without registering as a seller. Everything is
 * platform owned until an admin approves the submission.
 */
class ContributorBookController extends Controller
{
    public function __construct(private readonly RoyaltyService $royalties) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 50);

        $query = Product::query()
            ->where('contributor_id', $request->user()->id)
            ->whereNull('vendor_id')
            ->with([
                'category',
                'contributor:id,name',
                'publisher:id,name,slug,logo_url',
                'royaltySplits.user:id,name',
                'royaltySplits.publisher:id,name',
            ])
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $books = $query->limit($limit + 1)->get();

        return response()->json([
            'data' => $books
                ->take($limit)
                ->map(fn (Product $product): array => [
                    'product' => (new ProductResource($product))->resolve($request),
                    'royalty' => $this->royalties->payload($product),
                ])
                ->values()
                ->all(),
            'has_more' => $books->count() > $limit,
            'platform_fee_percent' => Vendor::platformFeePercent(),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $validated = $this->validated($request);

        $validated['vendor_id'] = null;
        $validated['contributor_id'] = $request->user()->id;
        // The byline is what an author page and a search read, and a contributor
        // writing under their own name should not have to repeat it.
        $validated['author_name'] = trim((string) ($validated['author_name'] ?? '')) ?: $request->user()->name;
        $validated['product_type'] = Product::TYPE_EBOOK;
        $validated['slug'] = $this->uniqueSlug($validated['name']);
        $validated['currency'] = strtoupper($validated['currency'] ?? config('atutu.shop.currency', 'MMK'));
        $validated['condition'] = Product::CONDITION_NEW;
        $validated['stock_quantity'] = 0;
        $validated['track_stock'] = false;
        $validated['is_active'] = false;
        $validated['is_featured'] = false;
        $validated['submission_status'] = Product::SUBMISSION_PENDING;

        $product = Product::query()->create($validated);

        $audit->log('contributor.book_created', $request->user(), $product, [
            'name' => $product->name,
            'price' => $product->price,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'contributor:id,name', 'publisher:id,name,slug,logo_url'])))->resolve($request),
            201,
        );
    }

    public function update(Request $request, Product $product, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($request, $product);
        $this->assertEditable($product);

        $validated = $this->validated($request, $product);

        if (array_key_exists('sale_price', $validated) && $validated['sale_price'] === null) {
            $validated['sale_ends_at'] = null;
        }

        $product->fill($validated)->save();

        $audit->log('contributor.book_updated', $request->user(), $product, [
            'name' => $product->name,
            'price' => $product->price,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'contributor:id,name', 'publisher:id,name,slug,logo_url'])))->resolve($request),
        );
    }

    public function destroy(Request $request, Product $product, DigitalProductStorage $storage, ProductImageStorage $images, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($request, $product);
        $this->assertEditable($product);

        $storage->delete($product->digital_path);
        $images->delete($product->image_url);

        ProductRoyaltySplit::query()->where('product_id', $product->id)->delete();
        $product->delete();

        $audit->log('contributor.book_deleted', $request->user(), $product, [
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
        $this->assertOwner($request, $product);
        $this->assertEditable($product);

        $maxKb = max(1024, (int) config('atutu.shop.digital_max_kb', 102400));

        $request->validate([
            'file' => ['required', 'file', 'max:'.$maxKb, 'mimes:pdf,epub'],
        ]);

        $stored = $storage->store($request->file('file'), $product);
        $previous = $product->digital_path;

        $product->forceFill([
            'digital_path' => $stored['path'],
            'digital_file_name' => $stored['name'],
            'digital_mime' => $stored['mime'],
            'digital_size' => $stored['size'],
        ])->save();

        if ($previous !== null && $previous !== $stored['path']) {
            $storage->delete($previous);
        }

        $audit->log('contributor.book_file_uploaded', $request->user(), $product, [
            'name' => $product->name,
            'size' => $stored['size'],
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'contributor:id,name', 'publisher:id,name,slug,logo_url'])))->resolve($request),
        );
    }

    public function deleteFile(
        Request $request,
        Product $product,
        DigitalProductStorage $storage,
        AuditLogger $audit,
    ): JsonResponse {
        $this->assertOwner($request, $product);
        $this->assertEditable($product);

        $storage->delete($product->digital_path);

        $product->forceFill([
            'digital_path' => null,
            'digital_file_name' => null,
            'digital_mime' => null,
            'digital_size' => null,
        ])->save();

        $audit->log('contributor.book_file_removed', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'contributor:id,name', 'publisher:id,name,slug,logo_url'])))->resolve($request),
        );
    }

    public function uploadCover(Request $request, Product $product, AuditLogger $audit, ProductImageStorage $images): JsonResponse
    {
        $this->assertOwner($request, $product);
        $this->assertEditable($product);

        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.ProductImageStorage::MAX_KB],
        ]);

        $previous = $product->image_url;

        $product->forceFill([
            'image_url' => $images->store($request->file('image'), $product),
        ])->save();

        $images->delete($previous);

        $audit->log('contributor.book_cover_uploaded', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'contributor:id,name', 'publisher:id,name,slug,logo_url'])))->resolve($request),
        );
    }

    public function submit(Request $request, Product $product, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($request, $product);
        $this->assertEditable($product);

        if (! $product->hasDigitalFile()) {
            throw ValidationException::withMessages([
                'file' => ['Upload the book file (PDF or EPUB) before submitting for review.'],
            ]);
        }

        $product->forceFill([
            'submission_status' => Product::SUBMISSION_PENDING,
            'submitted_at' => now(),
            'reviewed_at' => null,
            'reviewed_by' => null,
            'review_note' => null,
            'is_active' => false,
        ])->save();

        $audit->log('contributor.book_submitted', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return response()->json(
            (new ProductResource($product->load(['category', 'contributor:id,name', 'publisher:id,name,slug,logo_url'])))->resolve($request),
        );
    }

    public function royalty(Request $request, Product $product): JsonResponse
    {
        $this->assertOwner($request, $product);

        return response()->json(['data' => $this->royalties->payload($product)]);
    }

    public function updateRoyalty(Request $request, Product $product, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($request, $product);

        $validated = $request->validate([
            'publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'credits' => ['nullable', 'array', 'max:20'],
            'credits.*.role' => ['required', Rule::in(ProductRoyaltySplit::ROLES)],
            'credits.*.name' => ['nullable', 'string', 'max:160'],
            'credits.*.user_phone' => ['nullable', 'string', 'max:20'],
            'credits.*.publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'credits.*.share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        if (array_key_exists('publisher_id', $validated)) {
            $publisherId = $validated['publisher_id'];

            if ($publisherId !== null) {
                $publisher = Publisher::query()->find($publisherId);

                if ($publisher === null || ! $publisher->isActive()) {
                    throw ValidationException::withMessages([
                        'publisher_id' => ['Choose an active publisher.'],
                    ]);
                }
            }

            $product->forceFill(['publisher_id' => $publisherId])->save();
        }

        if (array_key_exists('credits', $validated)) {
            $this->royalties->syncSplits($product, $validated['credits'] ?? []);
        }

        $audit->log('contributor.book_royalty_updated', $request->user(), $product, [
            'publisher_id' => $product->publisher_id,
            'credits' => count($validated['credits'] ?? []),
        ]);

        return response()->json(['data' => $this->royalties->payload($product->refresh())]);
    }

    public function publishers(): JsonResponse
    {
        return response()->json([
            'data' => Publisher::query()
                ->where('status', Publisher::STATUS_ACTIVE)
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'logo_url'])
                ->map(fn (Publisher $publisher): array => [
                    'id' => $publisher->id,
                    'name' => $publisher->name,
                    'slug' => $publisher->slug,
                    'logo_url' => $publisher->logo_url,
                ])
                ->values()
                ->all(),
        ]);
    }

    private function assertOwner(Request $request, Product $product): void
    {
        if ($product->vendor_id !== null || $product->contributor_id !== $request->user()->id) {
            abort(404);
        }
    }

    private function assertEditable(Product $product): void
    {
        $editable = $product->submitted_at === null
            || $product->submission_status === Product::SUBMISSION_REJECTED;

        if (! $editable) {
            throw ValidationException::withMessages([
                'book' => ['This book is under review or already published. Contact support to change it.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Product $product = null): array
    {
        $validated = $request->validate([
            'shop_category_id' => ['nullable', 'integer', 'exists:shop_categories,id'],
            'publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'author_name' => ['nullable', 'string', 'max:160'],
            'pages' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'language' => ['nullable', 'string', 'size:2'],
            'release_date' => ['nullable', 'date'],
            'sku' => [
                'nullable',
                'string',
                'max:80',
                Rule::unique('products', 'sku')->ignore($product?->id),
            ],
            'price' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'sale_price' => ['nullable', 'integer', 'min:0', 'max:1000000000', 'lt:price'],
            'sale_ends_at' => ['nullable', 'date'],
            'currency' => ['nullable', 'string', 'size:3'],
            'brand' => ['nullable', 'string', 'max:120'],
            'tags' => ['nullable', 'array', 'max:12'],
            'tags.*' => ['string', 'max:30'],
            'image_url' => ['nullable', 'url', 'max:500'],
        ]);

        if (isset($validated['shop_category_id'])) {
            $allowed = ShopCategory::query()
                ->whereKey((int) $validated['shop_category_id'])
                ->whereNull('vendor_id')
                ->where('is_active', true)
                ->exists();

            if (! $allowed) {
                throw ValidationException::withMessages([
                    'shop_category_id' => ['Choose a book category from the catalog.'],
                ]);
            }
        }

        if (! empty($validated['publisher_id'])) {
            $publisher = Publisher::query()->find((int) $validated['publisher_id']);

            if ($publisher === null || ! $publisher->isActive()) {
                throw ValidationException::withMessages([
                    'publisher_id' => ['Choose an active publisher.'],
                ]);
            }
        }

        return $validated;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? $base : 'book';
        $slug = $base;
        $suffix = 2;

        while (Product::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
