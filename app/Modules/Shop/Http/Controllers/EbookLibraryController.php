<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\BookShelf;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Services\BookLibraryService;
use App\Modules\Shop\Services\BookShelfService;
use App\Modules\Shop\Services\ProductAccessService;
use App\Modules\Shop\Services\ShopCatalogService;
use App\Modules\Shop\Support\DigitalProductStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The doors the Books screens read: the shelved front page, a shelf or an author
 * seen in full, one book with everything a reader needs before opening it, the free
 * claim, the bookmark and the "recently viewed" strip.
 *
 * Everything here is a read over the same catalogue the Shop uses; the only write
 * paths are the two a reader makes — claiming a free title and saving a page.
 */
class EbookLibraryController extends Controller
{
    public function __construct(
        private readonly BookShelfService $shelves,
        private readonly BookLibraryService $library,
        private readonly ShopCatalogService $catalog,
    ) {}

    public function home(Request $request): JsonResponse
    {
        $rails = [];

        foreach ($this->shelves->filled() as $row) {
            $rails[] = $this->shelfPayload($request, $row['shelf'], $row['items']);
        }

        return response()->json([
            'stats' => $this->library->stats(),
            'categories' => $this->categories($request),
            'shelves' => $rails,
            'continue_reading' => $this->library->continueReading($request->user())
                ->map(fn (array $row): array => [
                    'product' => (new ProductResource($row['product']))->resolve($request),
                    'progress' => $row['progress'],
                ])
                ->values()
                ->all(),
            'recently_viewed' => $this->library->recentlyViewed($request->user())
                ->map(fn (Product $product): array => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function shelf(Request $request, BookShelf $shelf): JsonResponse
    {
        if (! $shelf->is_active) {
            abort(404);
        }

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $items = $this->shelves->shelfQuery($shelf)
            ->skip(($page - 1) * $limit)
            ->take($limit + 1)
            ->get();

        return response()->json([
            'shelf' => $this->shelfMeta($shelf),
            'data' => $items->take($limit)
                ->map(fn (Product $product): array => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $items->count() > $limit,
            'page' => $page,
        ]);
    }

    public function authors(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);
        $offset = (int) ($validated['offset'] ?? 0);
        $term = trim((string) ($validated['q'] ?? ''));

        $rows = $this->library->authors($limit + 1, $offset);

        if ($term !== '') {
            $needle = mb_strtolower($term);
            $rows = $rows->filter(fn (array $row): bool => str_contains(mb_strtolower($row['author_name']), $needle))->values();
        }

        $total = $this->library->stats()['authors'];

        return response()->json([
            'data' => $rows->take($limit)
                ->map(fn (array $row): array => $this->authorPayload($row))
                ->values()
                ->all(),
            'has_more' => $offset + $limit < $total,
            'total' => $total,
        ]);
    }

    public function author(Request $request, string $author): JsonResponse
    {
        $name = urldecode($author);
        $summary = $this->library->authorSummary($name);

        if ($summary === null) {
            abort(404);
        }

        $books = $this->library->booksByAuthor($name)->get();

        return response()->json([
            'author' => $this->authorPayload($summary),
            'data' => $books
                ->map(fn (Product $product): array => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, Product $product, ProductAccessService $access, DigitalProductStorage $storage): JsonResponse
    {
        if (! $product->isEbook() || ! $this->isVisible($product)) {
            abort(404);
        }

        $product->load([
            'category',
            'vendor',
            'contributor:id,name',
            'publisher:id,name,slug,logo_url',
            'royaltySplits.user:id,name',
            'royaltySplits.publisher:id,name',
        ]);

        $this->library->recordView($request->user(), $product);

        return response()->json([
            'product' => (new ProductResource($product))->resolve($request),
            'book' => $this->bookPayload($product),
            'access' => $access->accessFor($request->user(), $product),
            'progress' => $this->library->progressFor($request->user(), $product),
            'sample_url' => $product->hasPreview() ? $storage->previewUrl($product->preview_path) : null,
            'shelves' => $product->shelves()->where('is_active', true)->get()
                ->map(fn (BookShelf $shelf): array => $this->shelfMeta($shelf))
                ->values()
                ->all(),
            'more_from_author' => $product->authorLine() === null
                ? []
                : $this->library->booksByAuthor($product->authorLine())->whereKeyNot($product->id)->limit(8)->get()
                    ->map(fn (Product $row): array => (new ProductResource($row))->resolve($request))
                    ->values()
                    ->all(),
            'related' => $this->related($request, $product),
        ]);
    }

    public function claim(Request $request, Product $product, ProductAccessService $access): JsonResponse
    {
        if (! $product->isEbook() || ! $this->isVisible($product)) {
            abort(404);
        }

        if (! $product->isFree()) {
            return response()->json([
                'message' => 'This title is not free, so it has to be bought before it can be read.',
            ], 422);
        }

        $this->library->claim($request->user(), $product);

        return response()->json([
            'granted' => true,
            'access' => $access->accessFor($request->user(), $product->fresh()),
        ]);
    }

    public function sample(Request $request, Product $product, DigitalProductStorage $storage): JsonResponse
    {
        if (! $product->isEbook() || ! $product->hasPreview()) {
            abort(404);
        }

        $url = $storage->previewUrl($product->preview_path);

        if ($url === null) {
            abort(404);
        }

        return response()->json([
            'url' => $url,
            'size' => $product->preview_size === null ? null : (int) $product->preview_size,
            'expires_at' => now()->addSeconds(max(60, (int) config('atutu.shop.digital_url_ttl', 3600)))
                ->toIso8601String(),
        ]);
    }

    public function progress(Request $request, Product $product): JsonResponse
    {
        return response()->json([
            'progress' => $this->library->progressFor($request->user(), $product),
        ]);
    }

    public function libraryProgress(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->library->progressMap($request->user()),
        ]);
    }

    public function updateProgress(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
            'page_count' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        $progress = $this->library->saveProgress(
            $request->user(),
            $product,
            (int) $validated['page'],
            isset($validated['page_count']) ? (int) $validated['page_count'] : null,
        );

        return response()->json(['progress' => $progress]);
    }

    public function recent(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        return response()->json([
            'data' => $this->library->recentlyViewed($request->user(), (int) ($validated['limit'] ?? 12))
                ->map(fn (Product $product): array => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function clearRecent(Request $request): JsonResponse
    {
        return response()->json(['cleared' => $this->library->clearRecent($request->user())]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function categories(Request $request): array
    {
        return ShopCategory::query()
            ->whereNull('vendor_id')
            ->where('is_active', true)
            ->whereHas('products', fn ($query) => $query->where('is_active', true)->where('product_type', Product::TYPE_EBOOK))
            ->withCount(['products' => fn ($query) => $query
                ->where('is_active', true)
                ->where('product_type', Product::TYPE_EBOOK)
                ->where(function ($query): void {
                    $query->whereNull('vendor_id')
                        ->orWhereHas('vendor', fn ($query) => $query->active());
                })])
            ->orderBy('name')
            ->get()
            ->map(fn (ShopCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'books' => (int) $category->products_count,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function shelfPayload(Request $request, BookShelf $shelf, iterable $items): array
    {
        return $this->shelfMeta($shelf) + [
            'items' => collect($items)
                ->map(fn (Product $product): array => (new ProductResource($product))->resolve($request))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shelfMeta(BookShelf $shelf): array
    {
        return [
            'slug' => $shelf->slug,
            'name' => $shelf->name,
            'name_my' => $shelf->name_my,
            'blurb' => $shelf->blurb,
            'kind' => $shelf->kind,
            'reference' => $shelf->reference,
        ];
    }

    /**
     * @return array{author_name: string, books: int, latest_product_id: int, slug: string}
     */
    private function authorPayload(array $row): array
    {
        return $row + ['slug' => rawurlencode($row['author_name'])];
    }

    /**
     * @return array{format: string, pages: int|null, language: string|null, author: string|null, free: bool}
     */
    private function bookPayload(Product $product): array
    {
        $meta = $product->bookMetadata();

        return [
            'format' => $meta['format'],
            'pages' => $meta['pages'],
            'language' => $meta['language'],
            'author' => $product->authorLine(),
            'free' => $product->isFree(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function related(Request $request, Product $product): array
    {
        $limit = 8;

        $rows = $product->shop_category_id === null
            ? collect()
            : $this->ebooks()->where('shop_category_id', $product->shop_category_id)->limit($limit)->get();

        if ($rows->count() < $limit) {
            $fill = $this->ebooks()
                ->whereKeyNot($rows->pluck('id')->push($product->id)->all())
                ->limit($limit - $rows->count())
                ->get();

            $rows = $rows->concat($fill)->unique('id')->values();
        }

        return $rows->map(fn (Product $row): array => (new ProductResource($row))->resolve($request))
            ->values()
            ->all();
    }

    /**
     * The catalogue a reader is allowed to see, narrowed to books and ordered the
     * way a shelf is: newest first.
     *
     * @return Builder<Product>
     */
    private function ebooks(?int $excludeId = null): Builder
    {
        return $this->catalog->visibleProducts()
            ->where('product_type', Product::TYPE_EBOOK)
            ->when($excludeId !== null, fn (Builder $query) => $query->whereKeyNot($excludeId))
            ->orderByDesc('products.id');
    }

    private function isVisible(Product $product): bool
    {
        return $this->catalog->visibleProducts()->whereKey($product->id)->exists();
    }
}
