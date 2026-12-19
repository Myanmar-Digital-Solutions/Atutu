<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\CategoryResource;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\ProductView;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Services\ProductAccessService;
use App\Modules\Shop\Services\ShopCatalogService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class CatalogController extends Controller
{
    public const CATEGORIES_CACHE_KEY = 'atutu.shop.categories.v2';

    public function __construct(private readonly ShopCatalogService $catalog) {}

    /**
     * Type-filtered category lists are cached under their own key, so forgetting only
     * the base key left the Music, Ebook and Physical tabs serving counts from before
     * an admin edit. Every writer goes through here to drop them together.
     */
    public static function forgetCategories(): void
    {
        Cache::forget(self::CATEGORIES_CACHE_KEY);

        foreach (Product::TYPES as $type) {
            Cache::forget(self::CATEGORIES_CACHE_KEY.'.'.$type);
        }
    }

    public function categories(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', Rule::in(Product::TYPES)],
        ]);

        $type = $validated['type'] ?? null;
        $cacheKey = self::CATEGORIES_CACHE_KEY.($type === null ? '' : '.'.$type);

        $categories = ShopCategory::hydrate(Cache::remember(
            $cacheKey,
            (int) config('atutu.cache.catalog_categories_ttl', 300),
            fn () => ShopCategory::query()
                ->whereNull('vendor_id')
                ->where('is_active', true)
                ->when($type !== null, fn ($query) => $query->whereHas(
                    'products',
                    fn ($query) => $query->where('is_active', true)->where('product_type', $type),
                ))
                ->withCount(['products' => function ($query) use ($type): void {
                    $query->where('is_active', true)
                        ->when($type !== null, fn ($query) => $query->where('product_type', $type))
                        ->where(function ($query): void {
                            $query->whereNull('vendor_id')
                                ->orWhereHas('vendor', fn ($query) => $query->active());
                        });
                }])
                ->orderBy('position')
                ->orderBy('name')
                ->get()
                ->map(fn (ShopCategory $category) => $category->getAttributes())
                ->values()
                ->all(),
        ));

        return response()->json([
            'data' => $categories
                ->map(fn (ShopCategory $category) => (new CategoryResource($category))->resolve())
                ->all(),
        ]);
    }

    public function brands(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $brands = $this->catalog->shelfProducts()
            ->whereNotNull('brand')
            ->where('brand', '<>', '')
            ->selectRaw('brand, COUNT(*) AS products_count')
            ->groupBy('brand')
            ->orderByDesc('products_count')
            ->orderBy('brand')
            ->limit((int) ($validated['limit'] ?? 40))
            ->get()
            ->map(fn ($row): array => [
                'name' => (string) $row->brand,
                'products_count' => (int) $row->products_count,
            ])
            ->all();

        return response()->json(['data' => $brands]);
    }

    public function recentlyViewed(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $limit = (int) ($validated['limit'] ?? 10);

        $views = ProductView::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('viewed_at')
            ->limit($limit)
            ->pluck('product_id');

        if ($views->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $products = $this->visibleProducts()
            ->whereIn('id', $views->all())
            ->get()
            ->keyBy('id');

        return response()->json([
            'data' => $views
                ->map(fn ($id) => $products->get($id))
                ->filter()
                ->map(fn (Product $product) => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', 'max:160'],
            'vendor' => ['nullable', 'string', 'max:160'],
            'type' => ['nullable', Rule::in(Product::TYPES)],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(['newest', 'price_asc', 'price_desc', 'name', 'rating', 'popular', 'read', 'size_asc', 'size_desc'])],
            'in_stock' => ['nullable', 'boolean'],
            'free' => ['nullable', 'boolean'],
            'format' => ['nullable', Rule::in(['pdf', 'epub'])],
            'price_min' => ['nullable', 'integer', 'min:0'],
            'price_max' => ['nullable', 'integer', 'min:0'],
            'brand' => ['nullable', 'string', 'max:120'],
            'rating_min' => ['nullable', 'integer', 'min:1', 'max:5'],
            'condition' => ['nullable', Rule::in(Product::CONDITIONS)],
            'featured' => ['nullable', 'boolean'],
            'on_sale' => ['nullable', 'boolean'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $sort = $validated['sort'] ?? 'newest';
        $page = (int) ($validated['page'] ?? 1);
        $offset = ($page - 1) * $limit;

        $query = $this->visibleProducts();

        if (isset($validated['vendor']) && trim($validated['vendor']) !== '') {
            $vendor = trim($validated['vendor']);

            if (ctype_digit($vendor)) {
                $query->where('vendor_id', (int) $vendor);
            } else {
                $query->whereHas('vendor', fn ($query) => $query->where('slug', $vendor));
            }
        }

        if (isset($validated['category'])) {
            $category = $validated['category'];

            if (ctype_digit($category)) {
                $query->where('shop_category_id', (int) $category);
            } else {
                $query->whereHas('category', fn ($query) => $query->where('slug', $category));
            }
        }

        if (isset($validated['type'])) {
            $query->where('product_type', $validated['type']);
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function ($query) use ($term): void {
                $query->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('author_name', 'like', $term)
                    ->orWhere('sku', 'like', $term);
            });
        }

        if ($request->boolean('in_stock')) {
            $query->inStock();
        }

        if (isset($validated['price_min'])) {
            $query->whereRaw($this->effectivePriceSql().' >= ?', [now(), (int) $validated['price_min']]);
        }

        if (isset($validated['price_max'])) {
            $query->whereRaw($this->effectivePriceSql().' <= ?', [now(), (int) $validated['price_max']]);
        }

        if (isset($validated['brand']) && trim($validated['brand']) !== '') {
            $query->where('brand', trim($validated['brand']));
        }

        if (isset($validated['condition'])) {
            $query->where('condition', $validated['condition']);
        }

        if (isset($validated['rating_min'])) {
            $query->whereRaw(
                '(SELECT AVG(rating) FROM product_reviews WHERE product_reviews.product_id = products.id '
                .'AND product_reviews.status = ?) >= ?',
                [ProductReview::STATUS_APPROVED, (int) $validated['rating_min']],
            );
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if ($request->boolean('on_sale')) {
            $query->whereRaw($this->effectivePriceSql().' < price', [now()]);
        }

        // A free title is a shelf, not a price bracket: 0 is the only value that
        // means "the seller opened it up", and a sale to zero counts too.
        if ($request->boolean('free')) {
            $query->whereRaw($this->effectivePriceSql().' = 0', [now()]);
        }

        if (isset($validated['format'])) {
            // The format is read off the stored file the same way Product::digitalMimeIsEpub()
            // reads it, so a filter can never disagree with the badge on the card.
            $isEpub = "lower(coalesce(digital_mime, '')) like '%epub%' or lower(coalesce(digital_file_name, '')) like '%.epub'";

            $query->where('product_type', Product::TYPE_EBOOK)
                ->whereRaw(($validated['format'] === 'epub' ? '' : 'not ')."({$isEpub})");
        }

        $this->applySort($query, $sort);
        $usesOffset = isset($validated['page']) || $sort !== 'newest';

        if ($usesOffset) {
            $products = $query->offset($offset)->limit($limit + 1)->get();
            $hasMore = $products->count() > $limit;
            $products = $products->take($limit);
        } else {
            if (isset($validated['before_id'])) {
                $query->where('id', '<', $validated['before_id']);
            }

            $products = $query->limit($limit + 1)->get();
            $hasMore = $products->count() > $limit;
            $products = $products->take($limit);
        }

        return response()->json([
            'data' => $products
                ->map(fn (Product $product) => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'page' => $usesOffset ? $page : 1,
        ]);
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'price_asc' => $query->orderByRaw($this->effectivePriceSql().' asc', [now()])->orderByDesc('id'),
            'price_desc' => $query->orderByRaw($this->effectivePriceSql().' desc', [now()])->orderByDesc('id'),
            'name' => $query->orderBy('name')->orderByDesc('id'),
            'popular' => $query->orderByDesc('play_count')->orderByDesc('id'),
            'read' => $query->orderByDesc(
                ProductView::query()->selectRaw('count(*)')->whereColumn('product_id', 'products.id'),
            )->orderByDesc('id'),
            'size_asc' => $query->orderByRaw('coalesce(digital_size, 0) asc')->orderByDesc('id'),
            'size_desc' => $query->orderByRaw('coalesce(digital_size, 0) desc')->orderByDesc('id'),
            'rating' => $query->orderByDesc(
                ProductReview::query()
                    ->selectRaw('AVG(rating)')
                    ->whereColumn('product_id', 'products.id')
                    ->where('status', ProductReview::STATUS_APPROVED),
            )->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };
    }

    private function effectivePriceSql(): string
    {
        return 'CASE WHEN sale_price IS NOT NULL AND sale_price < price '
            .'AND (sale_ends_at IS NULL OR sale_ends_at >= ?) THEN sale_price ELSE price END';
    }

    private function visibleProducts(): Builder
    {
        return $this->catalog->visibleProducts();
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        $product->load([
            'category',
            'vendor',
            'contributor:id,name',
            'variants',
            'images',
            'optionGroups.options',
            'publisher:id,name,slug,logo_url',
            'royaltySplits.user:id,name',
            'royaltySplits.publisher:id,name',
        ])
            ->loadCount(['reviews' => fn ($query) => $query->where('status', ProductReview::STATUS_APPROVED)])
            ->loadAvg(['reviews' => fn ($query) => $query->where('status', ProductReview::STATUS_APPROVED)], 'rating');

        if (! $product->isOrderable()) {
            abort(404);
        }

        $this->recordView($request, $product);

        return response()->json((new ProductResource($product))->resolve($request));
    }

    public function suggestions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $term = trim((string) ($validated['q'] ?? ''));
        $limit = (int) ($validated['limit'] ?? 6);

        if ($term === '') {
            return response()->json(['products' => [], 'categories' => []]);
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        $products = $this->visibleProducts()
            ->where(function (Builder $query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('brand', 'like', $like)
                    ->orWhere('sku', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $categories = ShopCategory::query()
            ->whereNull('vendor_id')
            ->where('is_active', true)
            ->where('name', 'like', $like)
            ->orderBy('position')
            ->limit(3)
            ->get(['id', 'name', 'slug']);

        return response()->json([
            'products' => $products
                ->map(fn (Product $product) => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
            'categories' => $categories
                ->map(fn (ShopCategory $category) => (new CategoryResource($category))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    private function recordView(Request $request, Product $product): void
    {
        $user = $request->user();

        if ($user === null) {
            return;
        }

        ProductView::query()->updateOrCreate(
            ['user_id' => $user->id, 'product_id' => $product->id],
            ['viewed_at' => now()],
        );
    }

    public function access(Request $request, Product $product, ProductAccessService $access): JsonResponse
    {
        if (! $product->isOrderable()) {
            abort(404);
        }

        return response()->json($access->accessFor($request->user(), $product));
    }

    public function library(Request $request, ProductAccessService $access): JsonResponse
    {
        return response()->json([
            'data' => $access->library($request->user())
                ->map(fn (array $row): array => [
                    'product' => (new ProductResource($row['product']))->resolve($request),
                    'access' => $row['access'],
                ])
                ->values()
                ->all(),
        ]);
    }

    public function related(Request $request, Product $product): JsonResponse
    {
        if (! $product->isOrderable()) {
            abort(404);
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $limit = (int) ($validated['limit'] ?? 6);
        $related = collect();

        if ($product->shop_category_id !== null) {
            $related = $this->visibleProducts()
                ->where('shop_category_id', $product->shop_category_id)
                ->whereKeyNot($product->id)
                ->orderByDesc('id')
                ->limit($limit)
                ->get();
        }

        if ($related->count() < $limit) {
            $fill = $this->visibleProducts()
                ->whereKeyNot([$product->id, ...$related->pluck('id')->all()])
                ->orderByDesc('id')
                ->limit($limit - $related->count())
                ->get();

            $related = $related->concat($fill);
        }

        return response()->json([
            'data' => $related
                ->map(fn (Product $item) => (new ProductResource($item))->resolve($request))
                ->values()
                ->all(),
        ]);
    }
}
