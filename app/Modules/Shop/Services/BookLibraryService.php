<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\BookProgress;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductGrant;
use App\Modules\Shop\Models\ProductView;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The parts of a bookshop that are not the catalogue: what a reader can ask for on
 * the front page (counts, authors, a shelf of free titles), how a free title becomes
 * theirs, and where they stopped reading.
 *
 * Grants exist because ownership is one question everywhere else — paid order or
 * grant — so the reader, My library and the download link never branch for a
 * zero-price book.
 */
class BookLibraryService
{
    private const STATS_CACHE_KEY = 'books.stats.v1';

    public function __construct(private readonly ShopCatalogService $catalog) {}

    /**
     * @return array{books: int, free: int, authors: int, publishers: int}
     */
    public function stats(): array
    {
        return Cache::remember(self::STATS_CACHE_KEY, (int) config('atutu.cache.catalog_categories_ttl', 300), function (): array {
            $base = $this->visibleEbooks();

            return [
                'books' => (clone $base)->count(),
                'free' => (clone $base)->where('price', 0)->count(),
                'authors' => (clone $base)
                    ->setEagerLoads([])
                    ->whereNotNull('author_name')
                    ->where('author_name', '!=', '')
                    ->distinct()
                    ->count('author_name'),
                'publishers' => Publisher::query()->where('status', Publisher::STATUS_ACTIVE)->count(),
            ];
        });
    }

    /**
     * @return array{author_name: string, books: int, latest_product_id: int}
     */
    public function authorSummary(string $authorName): ?array
    {
        return $this->authors(1, 0, $authorName)->first();
    }

    /**
     * The byline is free text the seller or contributor typed, so the directory is a
     * grouped read over the catalogue rather than a table nobody keeps in step.
     *
     * @return Collection<int, array{author_name: string, books: int, latest_product_id: int}>
     */
    public function authors(int $limit = 24, int $offset = 0, ?string $only = null): Collection
    {
        return $this->visibleEbooks()
            ->setEagerLoads([])
            ->whereNotNull('author_name')
            ->where('author_name', '!=', '')
            ->when($only !== null, fn (Builder $query) => $query->where('author_name', $only))
            ->select('author_name')
            ->selectRaw('count(*) as books, max(products.id) as latest_product_id')
            ->groupBy('author_name')
            ->orderByDesc('books')
            ->orderBy('author_name')
            ->skip($offset)
            ->take($limit)
            ->get()
            ->map(fn (Product $row): array => [
                'author_name' => (string) $row->author_name,
                'books' => (int) $row->books,
                'latest_product_id' => (int) $row->latest_product_id,
            ])
            ->values();
    }

    /**
     * @return Builder<Product>
     */
    public function booksByAuthor(string $authorName): Builder
    {
        return $this->visibleEbooks()->where('author_name', $authorName)->orderByDesc('id');
    }

    public function claim(User $user, Product $product): ProductGrant
    {
        return ProductGrant::query()->firstOrCreate(
            ['user_id' => $user->id, 'product_id' => $product->id],
            ['source' => ProductGrant::SOURCE_FREE],
        );
    }

    public function hasClaim(User $user, Product $product): bool
    {
        return ProductGrant::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->exists();
    }

    /**
     * @return array{page: int, page_count: int|null, percent: int, completed_at: string|null, last_opened_at: string|null}|null
     */
    public function progressFor(User $user, Product $product): ?array
    {
        $row = BookProgress::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->first();

        return $row === null ? null : $this->progressPayload($row);
    }

    /**
     * @return array{page: int, page_count: int|null, percent: int, completed_at: string|null, last_opened_at: string|null}
     */
    public function saveProgress(User $user, Product $product, int $page, ?int $pageCount = null): array
    {
        $total = $pageCount ?? $product->pages ?? null;
        $page = max(1, $page);

        if ($total !== null && $total > 0) {
            $page = min($page, $total);
        }

        $percent = $total !== null && $total > 0
            ? (int) floor($page / $total * 100)
            : 0;

        $row = BookProgress::query()->firstOrNew(
            ['user_id' => $user->id, 'product_id' => $product->id],
        );

        $row->fill([
            'page' => $page,
            'page_count' => $total,
            'percent' => min(100, $percent),
            'last_opened_at' => now(),
        ])->save();

        if ($total !== null && $total > 0 && $page >= $total) {
            $row->completed_at = $row->completed_at ?? now();
        } elseif ($page < ($total ?? PHP_INT_MAX)) {
            $row->completed_at = null;
        }

        $row->save();

        return $this->progressPayload($row);
    }

    /**
     * My library shows every owned title at once, so it asks for the bookmarks in one
     * read instead of one per shelf row.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function progressMap(User $user, int $limit = 80): Collection
    {
        return BookProgress::query()
            ->where('user_id', $user->id)
            ->orderByDesc('last_opened_at')
            ->limit($limit)
            ->get()
            ->map(fn (BookProgress $row): array => array_merge(
                ['product_id' => (int) $row->product_id],
                $this->progressPayload($row),
            ))
            ->values();
    }

    /**
     * @return Collection<int, array{product: Product, progress: array<string, mixed>}>
     */
    public function continueReading(User $user, int $limit = 8): Collection
    {
        return BookProgress::query()
            ->where('user_id', $user->id)
            ->whereNull('completed_at')
            ->orderByDesc('last_opened_at')
            ->limit($limit)
            ->with(['product' => fn ($query) => $query->with(['category', 'publisher:id,name,slug,logo_url'])])
            ->get()
            ->filter(fn (BookProgress $row): bool => $row->product !== null && $row->product->isEbook())
            ->map(fn (BookProgress $row): array => [
                'product' => $row->product,
                'progress' => $this->progressPayload($row),
            ])
            ->values();
    }

    /**
     * @return Collection<int, Product>
     */
    public function recentlyViewed(User $user, int $limit = 12): Collection
    {
        $ids = ProductView::query()
            ->where('user_id', $user->id)
            ->orderByDesc('viewed_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('product_id');

        if ($ids->isEmpty()) {
            return collect();
        }

        $byId = $this->visibleEbooks()
            ->whereIn('id', $ids->all())
            ->get()
            ->keyBy('id');

        return $ids
            ->map(fn ($id) => $byId->get($id))
            ->filter()
            ->values();
    }

    public function clearRecent(User $user): int
    {
        return ProductView::query()
            ->where('user_id', $user->id)
            ->whereHas('product', fn (Builder $query) => $query->where('product_type', Product::TYPE_EBOOK))
            ->delete();
    }

    public function recordView(User $user, Product $product): void
    {
        ProductView::query()->updateOrCreate(
            ['user_id' => $user->id, 'product_id' => $product->id],
            ['viewed_at' => now()],
        );
    }

    public function forgetCaches(): void
    {
        Cache::forget(self::STATS_CACHE_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    private function progressPayload(BookProgress $row): array
    {
        return [
            'page' => (int) $row->page,
            'page_count' => $row->page_count === null ? null : (int) $row->page_count,
            'percent' => (int) $row->percent,
            'completed' => $row->completed_at !== null,
            'completed_at' => optional($row->completed_at)->toIso8601String(),
            'last_opened_at' => optional($row->last_opened_at)->toIso8601String(),
        ];
    }

    /**
     * @return Builder<Product>
     */
    private function visibleEbooks(): Builder
    {
        return $this->catalog->visibleProducts()->where('product_type', Product::TYPE_EBOOK);
    }
}
