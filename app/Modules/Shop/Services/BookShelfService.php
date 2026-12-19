<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\BookShelf;
use App\Modules\Shop\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The bookshop front page is a set of shelves, not a product list: newest, free,
 * a genre, one author's run. A shelf either carries its own ordered rows or names a
 * rule the catalogue is read through, so an admin can retune a rail without moving
 * products and a generated rail never goes stale when a new title is published.
 */
class BookShelfService
{
    private const CACHE_KEY = 'books.shelves.v1';

    public function __construct(private readonly ShopCatalogService $catalog) {}

    /**
     * @return Collection<int, BookShelf>
     */
    public function shelves(): Collection
    {
        return BookShelf::hydrate(Cache::remember(
            self::CACHE_KEY,
            (int) config('atutu.cache.catalog_categories_ttl', 300),
            fn () => BookShelf::query()->active()->get()
                ->map(fn (BookShelf $shelf) => $shelf->getAttributes())
                ->values()
                ->all(),
        ));
    }

    /**
     * @return Collection<int, Product>
     */
    public function items(BookShelf $shelf, ?int $limit = null): Collection
    {
        $query = $this->shelfQuery($shelf);
        $size = max(1, min($limit ?? $shelf->item_limit ?: 12, 50));

        return $query->limit($size)->get();
    }

    /**
     * @return Builder<Product>
     */
    public function shelfQuery(BookShelf $shelf): Builder
    {
        $query = $this->catalog->visibleProducts()->where('product_type', Product::TYPE_EBOOK);

        $reference = trim((string) ($shelf->reference ?? ''));

        return match ($shelf->kind) {
            BookShelf::KIND_MANUAL => $query
                ->join('book_shelf_product', 'book_shelf_product.product_id', '=', 'products.id')
                ->where('book_shelf_product.book_shelf_id', $shelf->id)
                ->orderBy('book_shelf_product.position')
                ->orderByDesc('products.id'),

            BookShelf::KIND_CATEGORY => $reference === ''
                ? $query->whereRaw('1 = 0')
                : $query->whereHas(
                    'category',
                    fn (Builder $query) => ctype_digit($reference)
                        ? $query->whereKey((int) $reference)
                        : $query->where('slug', $reference),
                ),

            BookShelf::KIND_AUTHOR => $reference === ''
                ? $query->whereRaw('1 = 0')
                : $query->where('author_name', $reference)->orderByDesc('id'),

            BookShelf::KIND_TAG => $reference === ''
                ? $query->whereRaw('1 = 0')
                : $query->whereJsonContains('tags', $reference),

            BookShelf::KIND_FREE => $query
                ->where('price', 0)
                ->where(fn (Builder $query) => $query->whereNull('sale_price')->orWhere('sale_price', 0))
                ->orderByDesc('id'),

            BookShelf::KIND_POPULAR => $query
                ->withCount('views')
                ->orderByDesc('views_count')
                ->orderByDesc('id'),

            default => $query->orderByDesc('id'),
        };
    }

    /**
     * A shelf with nothing under it is worse than no shelf: the rail would render an
     * empty strip on the front page, so callers drop it.
     *
     * @return list<array{shelf: BookShelf, items: Collection<int, Product>}>
     */
    public function filled(?int $limit = null, ?Collection $shelves = null): array
    {
        $rows = [];

        foreach ($shelves ?? $this->shelves() as $shelf) {
            $items = $this->items($shelf, $limit);

            if ($items->isEmpty()) {
                continue;
            }

            $rows[] = ['shelf' => $shelf, 'items' => $items];
        }

        return $rows;
    }

    public function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
