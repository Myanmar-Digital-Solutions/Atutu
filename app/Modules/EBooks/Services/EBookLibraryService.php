<?php

namespace App\Modules\EBooks\Services;

use App\Modules\EBooks\Models\EBookDownload;
use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Models\EBookListenProgress;
use App\Modules\EBooks\Models\EBookPrintEdition;
use App\Modules\EBooks\Models\EBookPromotion;
use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Models\EBookRentalPlan;
use App\Modules\EBooks\Models\EBookSeries;
use App\Modules\EBooks\Support\MyanmarAlphabet;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\BookLibraryService;
use App\Modules\Shop\Services\ShopCatalogService;
use App\Modules\Shop\Services\ProductAccessService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The front of the bookshop: what a reader sees before they open anything.
 *
 * Rails and search results are built from Shop's visible e-book catalogue so a title hidden,
 * unapproved or delisted there cannot leak in here, and every card carries the same handful
 * of facts a reader decides with — price, formats, how far they got, whether it is borrowed
 * and until when.
 *
 * Access and progress are resolved for a whole page at once rather than per card. A home
 * screen with forty books would otherwise issue a hundred and twenty queries before it could
 * draw a cover.
 */
class EBookLibraryService
{
    private const AUTHOR_CACHE_KEY = 'ebooks.authors.my.v1';

    public function __construct(
        private readonly ShopCatalogService $catalog,
        private readonly BookLibraryService $books,
        private readonly ProductAccessService $owned,
        private readonly EBookAccessService $rights,
        private readonly EBookRentalService $rentals,
        private readonly EBookReaderService $reader,
        private readonly EBookSeriesService $series,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function home(?User $user): array
    {
        $continue = $user === null ? collect() : $this->books->continueReading($user, 10);
        $listening = $user === null ? collect() : EBookListenProgress::query()
            ->where('user_id', $user->id)
            ->recent(8)
            ->with('product:id,name,author_name,image_url')
            ->get();

        return [
            'stats' => $this->books->stats() + [
                'audio' => $this->countFormat(EBookFile::KIND_AUDIO),
                'series' => EBookSeries::query()->where('kind', EBookSeries::KIND_SERIES)->count(),
                'magazines' => EBookSeries::query()->where('kind', EBookSeries::KIND_MAGAZINE)->count(),
                'cartoons' => EBookSeries::query()->where('kind', EBookSeries::KIND_COMIC)->count(),
                'borrowed' => $user === null ? 0 : $this->rentals->live($user)->count(),
            ],
            'currency' => config('atutu.ebooks.currency', 'MMK'),
            'free_day' => [
                'enabled' => (bool) config('atutu.ebooks.free_day.enabled', true),
                'weekday' => (int) config('atutu.ebooks.free_day.weekday', 5),
                'label' => EBookPromotion::freeDayLabel(),
                'today' => (int) now()->dayOfWeek === (int) config('atutu.ebooks.free_day.weekday', 5),
                'titles' => $this->cards(EBookPromotion::freeToday(12), $user),
            ],
            'continue_reading' => $continue
                ->map(fn (array $row): array => $this->card($row['product'], $user, ['progress' => $row['progress']]))
                ->all(),
            'listening' => $listening
                ->map(fn (EBookListenProgress $row): array => $row->payload() + [
                    'name' => $row->product?->name,
                    'author' => $row->product?->authorLine(),
                    'cover_url' => $row->product?->image_url,
                ])
                ->all(),
            'borrowed' => $user === null ? [] : $this->rentals->live($user)
                ->map(fn (EBookRental $rental): array => $rental->payload() + [
                    'name' => $rental->product?->name,
                    'author' => $rental->product?->authorLine(),
                    'cover_url' => $rental->product?->image_url,
                ])
                ->values()
                ->all(),
            'new_arrivals' => $this->cards($this->visible()->latest('id')->limit(14)->get(), $user),
            'popular' => $this->cards((clone $this->visible())->orderByDesc('play_count')->limit(14)->get(), $user),
            'cheap' => $this->cards((clone $this->visible())->orderBy('price')->limit(14)->get(), $user),
            'audio' => $this->cards($this->byFormat(EBookFile::KIND_AUDIO, 14), $user),
            'epub' => $this->cards($this->byFormat(EBookFile::KIND_EPUB, 14), $user),
            'serials' => $this->series->browse(EBookSeries::KIND_SERIES, 12),
            'magazines' => $this->series->browse(EBookSeries::KIND_MAGAZINE, 12),
            'cartoons' => $this->series->browse(EBookSeries::KIND_COMIC, 12),
            'updates' => $user === null ? [] : $this->series->updates($user, 10),
            'rental_plans' => $this->rentals->plans(),
            'authors' => $this->authorIndex(20, 0)['groups'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function browse(?User $user, array $filters = []): array
    {
        $query = $this->visible();
        $limit = max(1, min(60, (int) ($filters['limit'] ?? config('atutu.ebooks.search_limit', 20))));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $needle = MyanmarAlphabet::normalize($search);
            $query->where(function (Builder $q) use ($needle, $search): void {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('author_name', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%');

                if ($needle !== '' && $needle !== $search) {
                    $q->orWhere('name', 'like', '%'.$needle.'%');
                }
            });
        }

        if (! empty($filters['author'])) {
            $query->where('author_name', 'like', '%'.trim((string) $filters['author']).'%');
        }

        if (! empty($filters['language'])) {
            $query->where('language', $filters['language']);
        }

        if (! empty($filters['category'])) {
            $query->where('shop_category_id', (int) $filters['category']);
        }

        if (($filters['max_price'] ?? null) !== null && $filters['max_price'] !== '') {
            $query->where('price', '<=', (int) $filters['max_price']);
        }

        if (($filters['free'] ?? null) === true || ($filters['free'] ?? '') === '1') {
            $query->where('price', 0);
        }

        $format = (string) ($filters['format'] ?? '');

        if (in_array($format, EBookFile::KINDS, true) && $format !== EBookFile::KIND_SAMPLE) {
            $query->whereIn('id', EBookFile::query()->where('kind', $format)->pluck('product_id')->push(-1));
        }

        $sort = (string) ($filters['sort'] ?? 'recent');

        match ($sort) {
            'price' => $query->orderBy('price')->orderByDesc('id'),
            'name' => $query->orderBy('name'),
            'author' => $query->orderBy('author_name')->orderByDesc('id'),
            'popular' => $query->orderByDesc('play_count')->orderByDesc('id'),
            default => $query->latest('id'),
        };

        $paginator = $query->paginate($limit, ['*'], 'page', $page);

        return [
            'items' => $this->cards($paginator->getCollection(), $user),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'pages' => $paginator->lastPage(),
            'limit' => $limit,
        ];
    }

    /**
     * Everything one title page needs: the book, the files a reader may open, what borrowing
     * costs, the marks they left, and the shelves of the run it belongs to.
     *
     * @return array<string, mixed>
     */
    public function title(Product $product, ?User $user): array
    {
        $access = $this->rights->resolve($user, $product);
        $plans = EBookRentalPlan::query()->active()->orderBy('position')->orderBy('id')->get();

        $series = EBookSeries::query()->where('product_id', $product->id)->first();

        return [
            'book' => $this->card($product, $user, ['access' => $access]),
            'detail' => [
                'description' => $product->description,
                'pages' => $product->pages === null ? null : (int) $product->pages,
                'language' => $product->language,
                'sku' => $product->sku,
                'publisher' => $product->publisher?->name,
                'vendor' => $product->vendor?->name,
                'tags' => Collection::make($product->tags ?? [])->take(12)->values()->all(),
                'meta' => $product->bookMetadata(),
                'holds' => $this->rentals->holds($product),
            ],
            'access' => $access,
            'rental' => [
                'plans' => $plans->map(fn (EBookRentalPlan $plan): array => $this->rentals->quote($product, $plan))->all(),
                'open' => $access['rental'],
            ],
            'price' => [
                'listed' => (int) $product->effectivePrice(),
                'promo' => EBookPromotion::priceFor($product),
                'free_today' => (bool) $access['free_today'],
                'currency' => $product->currency ?: config('atutu.ebooks.currency', 'MMK'),
            ],
            'reader' => $user === null ? null : [
                'settings' => $this->reader->settings($user, $product),
                'marks' => $this->reader->marks($user, $product),
                'listening' => $this->reader->listening($user, $product),
            ],
            'series' => $series === null ? null : $this->series->show($series, $user, 12),
            'print' => $this->printEdition($product),
            'more_from_author' => $this->cards(
                $this->visible()->where('author_name', $product->authorLine())->where('id', '!=', $product->id)->limit(8)->get(),
                $user,
            ),
            'related' => $this->cards(
                $this->visible()
                    ->where('id', '!=', $product->id)
                    ->where(fn (Builder $q) => $q->where('shop_category_id', $product->shop_category_id)->orWhere('author_name', $product->authorLine()))
                    ->limit(8)
                    ->get(),
                $user,
            ),
        ];
    }

    /**
     * The Friday shelf on its own, for the rail a reader taps when the home screen only
     * showed a preview of it.
     *
     * @return array<string, mixed>
     */
    public function freeDay(?User $user, int $limit = 20): array
    {
        $limit = max(1, min(60, $limit));

        return [
            'enabled' => (bool) config('atutu.ebooks.free_day.enabled', true),
            'weekday' => (int) config('atutu.ebooks.free_day.weekday', 5),
            'label' => EBookPromotion::freeDayLabel(),
            'today' => (int) now()->dayOfWeek === (int) config('atutu.ebooks.free_day.weekday', 5),
            'total' => EBookPromotion::todayRows()->count(),
            'items' => $this->cards(EBookPromotion::freeToday($limit), $user),
        ];
    }

    /**
     * One byline in full, paged. Kept beside the index so a shell that tapped a letter has
     * somewhere to go without re-querying the whole catalogue.
     *
     * @return array<string, mixed>
     */
    public function byAuthor(?User $user, string $author, int $limit = 20, int $offset = 0): array
    {
        $author = trim($author);
        $limit = max(1, min(60, $limit));
        $offset = max(0, $offset);

        $query = $this->visible()->where('author_name', $author);

        return [
            'author' => $author,
            'letter' => MyanmarAlphabet::initial($author),
            'total' => (int) $query->toBase()->getCountForPagination(),
            'items' => $this->cards($query->orderByDesc('id')->skip($offset)->take($limit)->get(), $user),
        ];
    }

    /**
     * The member's own shelf, in one call: bought titles, borrowed titles, what is half-read,
     * what is half-listened to, and what is downloaded.
     *
     * Purchases come from Shop's library so a book bought through any surface — the Books tile,
     * a bundle, a publisher's free claim — shows up here, then get narrowed to e-book rows.
     *
     * @return array<string, mixed>
     */
    public function shelf(User $user): array
    {
        $bought = collect($this->owned->library($user))
            ->filter(fn (array $row): bool => ($row['product'] ?? null) instanceof Product
                && $row['product']->product_type === Product::TYPE_EBOOK)
            ->map(fn (array $row): Product => $row['product'])
            ->values();

        $rentals = $this->rentals->live($user);
        $listening = EBookListenProgress::query()
            ->where('user_id', $user->id)
            ->recent(20)
            ->with('product:id,name,author_name,image_url')
            ->get();

        return [
            'owned' => $this->cards($bought, $user),
            'borrowed' => $rentals
                ->map(fn (EBookRental $rental): array => $rental->payload() + [
                    'name' => $rental->product?->name,
                    'author' => $rental->product?->authorLine(),
                    'cover_url' => $rental->product?->image_url,
                ])
                ->values()
                ->all(),
            'continue_reading' => $this->books->continueReading($user, 20)
                ->map(fn (array $row): array => $this->card($row['product'], $user, ['progress' => $row['progress']]))
                ->all(),
            'listening' => $listening
                ->map(fn (EBookListenProgress $row): array => $row->payload() + [
                    'name' => $row->product?->name,
                    'author' => $row->product?->authorLine(),
                    'cover_url' => $row->product?->image_url,
                ])
                ->all(),
            'offline' => EBookDownload::query()
                ->where('user_id', $user->id)
                ->with('product:id,name,author_name,image_url,product_type')
                ->latest('downloaded_at')
                ->limit(60)
                ->get()
                ->map(fn (EBookDownload $row): array => $row->payload() + [
                    'name' => $row->product?->name,
                    'author' => $row->product?->authorLine(),
                    'cover_url' => $row->product?->image_url,
                ])
                ->values()
                ->all(),
            'counts' => [
                'owned' => $bought->count(),
                'borrowed' => $rentals->count(),
                'listening' => $listening->count(),
                'offline' => EBookDownload::query()->where('user_id', $user->id)->count(),
            ],
            'cycle' => $this->rentals->cycleState($user),
        ];
    }

    /**
     * Authors the way a Myanmar reader looks for them: filed under the first letter of the
     * name in the recitation alphabet, with Latin bylines after the native letters.
     *
     * The distinct byline list is small enough (hundreds, not millions) to sort in PHP, which
     * is the only way to get this order at all — the database collation sorts Myanmar after
     * Latin and would file ဦးပုည under "#".
     *
     * @return array<string, mixed>
     */
    public function authorIndex(int $limit = 40, int $offset = 0, bool $fresh = false): array
    {
        $names = $fresh ? $this->authorNames() : Cache::remember(
            self::AUTHOR_CACHE_KEY,
            (int) config('atutu.cache.catalog_categories_ttl', 300),
            fn () => $this->authorNames(),
        );

        $initials = [];

        foreach ($names as $name) {
            $initials[MyanmarAlphabet::initial($name)][] = $name;
        }

        $groups = MyanmarAlphabet::sortedGroups($initials);
        $flat = [];

        foreach ($groups as $letter => $list) {
            foreach ($list as $name) {
                $flat[] = ['name' => $name, 'letter' => $letter];
            }
        }

        return [
            'total' => count($flat),
            'letters' => array_map(
                fn (string $letter, array $names): array => ['letter' => $letter, 'count' => count($names)],
                array_keys($groups),
                array_values($groups),
            ),
            'groups' => array_slice(
                array_map(
                    fn (string $letter, array $names): array => ['letter' => $letter, 'authors' => array_slice($names, 0, 60)],
                    array_keys($groups),
                    array_values($groups),
                ),
                max(0, $offset),
                max(1, min(60, $limit)),
            ),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cards(Collection $products, ?User $user): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $ids = $products->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $ownedIds = $user === null ? [] : $this->owned->ownedProductIds($user, $ids);
        $rentals = $user === null ? collect() : EBookRental::query()->live()->where('user_id', $user->id)->whereIn('product_id', $ids)->get()->keyBy('product_id');
        $progress = $user === null ? collect() : $this->books->progressMap($user, 200)->keyBy('product_id');
        $listening = $user === null ? collect() : EBookListenProgress::query()->where('user_id', $user->id)->whereIn('product_id', $ids)->get()->keyBy('product_id');
        $freeIds = EBookPromotion::openIds($ids);
        $prices = EBookPromotion::priceMap($ids);
        $formats = EBookFile::query()->whereIn('product_id', $ids)->get()->groupBy('product_id');

        return $products
            ->map(fn (Product $product): array => $this->card($product, $user, [
                'owned' => in_array((int) $product->id, $ownedIds, true),
                'rental' => $rentals->get($product->id),
                'progress' => $progress->get($product->id),
                'listening' => $listening->get($product->id),
                'free_today' => in_array((int) $product->id, $freeIds, true),
                'promo_price' => $prices[$product->id] ?? null,
                'files' => $formats->get($product->id, collect()),
            ]))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function card(Product $product, ?User $user, array $context = []): array
    {
        $files = $context['files'] ?? $this->rights->files($product);
        $rental = $context['rental'] ?? null;
        $progress = $context['progress'] ?? ($user === null ? null : $this->books->progressFor($user, $product));
        $listening = $context['listening'] ?? null;
        $owned = $context['owned'] ?? ($user === null ? false : $this->owned->owns($user, $product));
        $freeToday = $context['free_today'] ?? EBookPromotion::openTo($product);
        $promo = $context['promo_price'] ?? EBookPromotion::priceFor($product);

        return [
            'id' => (int) $product->id,
            'name' => $product->name,
            'author' => $product->authorLine(),
            'author_letter' => MyanmarAlphabet::initial($product->authorLine()),
            'cover_url' => $product->image_url,
            'price' => $promo ?? (int) $product->effectivePrice(),
            'listed_price' => (int) $product->effectivePrice(),
            'currency' => $product->currency ?: config('atutu.ebooks.currency', 'MMK'),
            'free' => $product->isFree(),
            'free_today' => (bool) $freeToday,
            'language' => $product->language,
            'pages' => $product->pages === null ? null : (int) $product->pages,
            'formats' => Collection::make($files)
                ->reject(fn ($file): bool => (is_array($file) ? $file['kind'] ?? null : $file->kind) === EBookFile::KIND_SAMPLE)
                ->map(fn ($file): string => is_array($file) ? (string) $file['kind'] : (string) $file->kind)
                ->unique()
                ->values()
                ->all(),
            'has_audio' => Collection::make($files)
                ->contains(fn ($file): bool => (is_array($file) ? $file['kind'] ?? null : $file->kind) === EBookFile::KIND_AUDIO),
            'read' => $progress === null ? null : Collection::make($progress)->only(['page', 'page_count', 'percent'])->all(),
            'listen' => $listening instanceof EBookListenProgress ? $listening->payload() : $listening,
            'owned' => (bool) $owned,
            'borrowed' => $rental instanceof EBookRental ? $rental->isOpen() : (bool) $rental,
            'ends_at' => $rental instanceof EBookRental ? $rental->ends_at?->toIso8601String() : null,
            'can_read' => (bool) ($owned || $freeToday || $product->isFree() || ($rental instanceof EBookRental && $rental->isOpen()) || ($context['access']['can_read'] ?? false)),
        ];
    }

    /**
     * The paper version of a digital title, with the things a buyer needs to decide: what it
     * is called, what it costs, and whether it is still in print.
     *
     * @return array<string, mixed>|null
     */
    private function printEdition(Product $product): ?array
    {
        $edition = EBookPrintEdition::query()->where('product_id', $product->id)->first();

        if ($edition === null) {
            return null;
        }

        $physical = $edition->physical;

        return $edition->payload() + [
            'name' => $physical?->name,
            'price' => $physical === null ? null : (int) $physical->effectivePrice(),
            'currency' => $physical?->currency ?: config('atutu.ebooks.currency', 'MMK'),
            'cover_url' => $physical?->image_url,
            'in_stock' => $physical === null ? false : $physical->inStock(),
            'orderable' => $physical instanceof Product && $physical->isOrderable(),
        ];
    }

    private function countFormat(string $kind): int
    {
        return (int) EBookFile::query()->where('kind', $kind)->distinct()->count('product_id');
    }

    /**
     * @return Collection<int, Product>
     */
    private function byFormat(string $kind, int $limit): Collection
    {
        $ids = EBookFile::query()->where('kind', $kind)->latest('id')->limit(200)->pluck('product_id')->unique();

        if ($ids->isEmpty()) {
            return collect();
        }

        return $this->visible()->whereIn('id', $ids)->limit($limit)->get();
    }

    /**
     * @return list<string>
     */
    private function authorNames(): array
    {
        return $this->visible()
            ->setEagerLoads([])
            ->whereNotNull('author_name')
            ->where('author_name', '!=', '')
            ->distinct()
            ->pluck('author_name')
            ->map(fn ($name): string => trim((string) $name))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return Builder<Product>
     */
    private function visible(): Builder
    {
        return $this->catalog->visibleProducts()->where('product_type', Product::TYPE_EBOOK);
    }
}
