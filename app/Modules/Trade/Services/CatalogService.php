<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeCategory;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Support\TradeMoney;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CatalogService
{
    /**
     * @var list<string>
     */
    private const PRODUCT_FIELDS = [
        'shop_product_id',
        'item_id',
        'trade_category_id',
        'title',
        'category',
        'description',
        'unit',
        'moq',
        'currency',
        'incoterms',
        'hs_code',
        'origin_country',
        'port_of_loading',
        'packaging',
        'attributes',
        'images',
        'certifications',
        'sample_available',
        'sample_price',
        'channel',
        'lead_time_days',
    ];

    public function __construct(private readonly TradeAuditService $audit) {}

    public function categoryIdFor(?string $slug): ?int
    {
        if ($slug === null || $slug === '') {
            return null;
        }

        return TradeCategory::query()->active()->where('slug', $slug)->value('id');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, TradeOrganization $organization, array $attributes): TradeProduct
    {
        $currency = TradeMoney::currency($attributes['currency'] ?? null);
        $tiers = $this->normalizeTiers($attributes['tiers'] ?? []);

        return DB::transaction(function () use ($actor, $organization, $attributes, $currency, $tiers): TradeProduct {
            $product = TradeProduct::query()->create([
                ...Arr::only($attributes, self::PRODUCT_FIELDS),
                'organization_id' => $organization->id,
                'trade_category_id' => $attributes['trade_category_id']
                    ?? $this->categoryIdFor($attributes['category'] ?? null),
                'slug' => $this->uniqueSlug((string) $attributes['title']),
                'category' => $attributes['category'] ?? 'other',
                'currency' => $currency,
                'currency_exponent' => TradeMoney::exponent($currency),
                'channel' => $attributes['channel'] ?? TradeProduct::CHANNEL_BOTH,
                'status' => TradeProduct::STATUS_DRAFT,
                'is_featured' => false,
                'views_count' => 0,
                'created_by' => $actor->id,
            ]);

            $this->writeTiers($product, $tiers, $currency);

            $this->audit->record($product, 'product.created', $actor, (int) $organization->id, null, $product->status);

            return $product->refresh()->load(['tiers', 'categoryRef']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, TradeOrganization $organization, TradeProduct $product, array $attributes): TradeProduct
    {
        $this->assertOwned($organization, $product);

        if (array_key_exists('currency', $attributes)) {
            $currency = TradeMoney::currency($attributes['currency']);
            $attributes['currency'] = $currency;
            $attributes['currency_exponent'] = TradeMoney::exponent($currency);
        }

        $product->fill(Arr::only($attributes, self::PRODUCT_FIELDS));

        if (isset($attributes['currency_exponent'])) {
            $product->currency_exponent = (int) $attributes['currency_exponent'];
        }

        if (array_key_exists('category', $attributes)) {
            $product->trade_category_id = $attributes['trade_category_id']
                ?? $this->categoryIdFor((string) $attributes['category']);
        }

        $product->save();

        if (array_key_exists('tiers', $attributes)) {
            $tiers = $this->normalizeTiers($attributes['tiers']);
            DB::transaction(fn () => $this->writeTiers($product, $tiers, (string) $product->currency));
        }

        $this->audit->record($product, 'product.updated', $actor, (int) $organization->id);

        return $product->refresh()->load(['tiers', 'categoryRef']);
    }

    public function publish(User $actor, TradeOrganization $organization, TradeProduct $product): TradeProduct
    {
        $this->assertOwned($organization, $product);

        if (! $organization->canTrade()) {
            throw ValidationException::withMessages([
                'organization' => ['Verify your organization before publishing products.'],
            ]);
        }

        if ($product->tiers()->count() === 0) {
            throw ValidationException::withMessages([
                'tiers' => ['Add at least one quantity price tier before publishing.'],
            ]);
        }

        $from = $product->status;
        $product->forceFill(['status' => TradeProduct::STATUS_ACTIVE])->save();

        $this->audit->record($product, 'product.published', $actor, (int) $organization->id, $from, $product->status);

        return $product->refresh()->load(['tiers', 'categoryRef']);
    }

    public function pause(User $actor, TradeOrganization $organization, TradeProduct $product): TradeProduct
    {
        $this->assertOwned($organization, $product);

        $from = $product->status;
        $product->forceFill(['status' => TradeProduct::STATUS_PAUSED])->save();

        $this->audit->record($product, 'product.paused', $actor, (int) $organization->id, $from, $product->status);

        return $product->refresh();
    }

    public function archive(User $actor, TradeOrganization $organization, TradeProduct $product): TradeProduct
    {
        $this->assertOwned($organization, $product);

        $from = $product->status;
        $product->forceFill(['status' => TradeProduct::STATUS_ARCHIVED])->save();

        $this->audit->record($product, 'product.archived', $actor, (int) $organization->id, $from, $product->status);

        return $product->refresh();
    }

    public function moderate(User $actor, TradeProduct $product, string $status): TradeProduct
    {
        if (! in_array($status, TradeProduct::STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose a valid product status.'],
            ]);
        }

        $from = $product->status;
        $product->forceFill(['status' => $status])->save();

        $this->audit->record(
            $product,
            'product.moderated',
            $actor,
            (int) $product->organization_id,
            $from,
            $product->status,
        );

        return $product->refresh()->load(['organization', 'tiers', 'categoryRef']);
    }

    public function setFeatured(User $actor, TradeProduct $product, bool $featured): TradeProduct
    {
        $product->forceFill(['is_featured' => $featured])->save();

        $this->audit->record(
            $product,
            $featured ? 'product.featured' : 'product.unfeatured',
            $actor,
            (int) $product->organization_id,
        );

        return $product->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createCategory(User $actor, array $attributes): TradeCategory
    {
        $category = TradeCategory::query()->create([
            'parent_id' => $attributes['parent_id'] ?? null,
            'slug' => $this->uniqueCategorySlug((string) ($attributes['slug'] ?? $attributes['name_en'])),
            'name_en' => $attributes['name_en'],
            'name_my' => $attributes['name_my'] ?? null,
            'icon' => $attributes['icon'] ?? null,
            'applies_to' => $attributes['applies_to'] ?? 'all',
            'position' => (int) ($attributes['position'] ?? 0),
            'is_active' => (bool) ($attributes['is_active'] ?? true),
        ]);

        $this->audit->record($category, 'category.created', $actor, null, null, null, null, [
            'slug' => $category->slug,
        ]);

        return $category;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateCategory(User $actor, TradeCategory $category, array $attributes): TradeCategory
    {
        if (! empty($attributes['slug'])) {
            $attributes['slug'] = $this->uniqueCategorySlug((string) $attributes['slug'], $category->id);
        } else {
            unset($attributes['slug']);
        }

        $category->fill(Arr::only($attributes, [
            'parent_id',
            'slug',
            'name_en',
            'name_my',
            'icon',
            'applies_to',
            'position',
            'is_active',
        ]));

        $category->save();

        $this->audit->record($category, 'category.updated', $actor);

        return $category->refresh();
    }

    public function toggleCategory(User $actor, TradeCategory $category): TradeCategory
    {
        $category->forceFill(['is_active' => ! $category->is_active])->save();

        $this->audit->record(
            $category,
            $category->is_active ? 'category.activated' : 'category.deactivated',
            $actor,
        );

        return $category->refresh();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function browse(array $filters): LengthAwarePaginator
    {
        $limit = max(1, (int) config('atutu.trades.list_limit', 30));

        return TradeProduct::query()
            ->active()
            ->with(['organization', 'categoryRef', 'tiers'])
            ->when(! empty($filters['channel']), fn (Builder $query) => $query->channel((string) $filters['channel']))
            ->when(! empty($filters['category']), fn (Builder $query) => $query->where('category', $filters['category']))
            ->when(! empty($filters['organization_id']), fn (Builder $query) => $query->where('organization_id', (int) $filters['organization_id']))
            ->when(! empty($filters['q']), function (Builder $query) use ($filters): void {
                $term = trim((string) $filters['q']);
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';

                $query->where(fn (Builder $inner) => $inner
                    ->where('title', 'like', $like)
                    ->orWhere('description', 'like', $like));

                $query->orderByRaw(
                    'CASE
                        WHEN LOWER(title) = ? THEN 0
                        WHEN LOWER(title) LIKE ? THEN 1
                        WHEN LOWER(title) LIKE ? THEN 2
                        WHEN LOWER(description) LIKE ? THEN 3
                        ELSE 4
                    END',
                    [mb_strtolower($term), mb_strtolower($term).'%', $like, $like],
                );
            })
            ->when(isset($filters['min_price']), fn (Builder $query) => $query->where('price_min', '>=', (int) $filters['min_price']))
            ->when(isset($filters['max_price']), fn (Builder $query) => $query->where('price_min', '<=', (int) $filters['max_price']))
            ->when(($filters['sort'] ?? null) === 'price_low', fn (Builder $query) => $query->orderBy('price_min'))
            ->when(($filters['sort'] ?? null) === 'price_high', fn (Builder $query) => $query->orderByDesc('price_min'))
            ->when(($filters['sort'] ?? null) === 'newest', fn (Builder $query) => $query->orderByDesc('created_at'))
            ->orderByDesc('is_featured')
            ->orderByDesc('created_at')
            ->paginate((int) ($filters['limit'] ?? $limit));
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, TradeProduct>
     */
    public function compare(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return TradeProduct::query()->whereRaw('1 = 0')->get();
        }

        return TradeProduct::query()
            ->active()
            ->whereKey(array_slice($ids, 0, 4))
            ->with(['organization', 'categoryRef', 'tiers'])
            ->get();
    }

    /**
     * @param  list<array<string, mixed>>  $rawTiers
     * @return list<array{min_qty: int, max_qty: int|null, unit_price: int}>
     */
    public function normalizeTiers(array $rawTiers): array
    {
        $max = max(1, (int) config('atutu.trades.catalog.max_tiers', 10));

        if (count($rawTiers) > $max) {
            throw ValidationException::withMessages([
                'tiers' => ['You can add at most '.$max.' price tiers.'],
            ]);
        }

        $tiers = [];

        foreach ($rawTiers as $index => $tier) {
            $minQty = (int) ($tier['min_qty'] ?? 0);
            $maxQty = isset($tier['max_qty']) && $tier['max_qty'] !== '' ? (int) $tier['max_qty'] : null;
            $unitPrice = (int) ($tier['unit_price'] ?? 0);

            if ($minQty < 1 || $unitPrice < 1) {
                throw ValidationException::withMessages([
                    "tiers.$index" => ['Each tier needs a minimum quantity and a positive unit price.'],
                ]);
            }

            if ($maxQty !== null && $maxQty < $minQty) {
                throw ValidationException::withMessages([
                    "tiers.$index" => ['The maximum quantity must be greater than the minimum.'],
                ]);
            }

            $tiers[] = [
                'min_qty' => $minQty,
                'max_qty' => $maxQty,
                'unit_price' => $unitPrice,
            ];
        }

        usort($tiers, fn (array $a, array $b) => $a['min_qty'] <=> $b['min_qty']);

        $seen = [];

        foreach ($tiers as $index => $tier) {
            if (isset($seen[$tier['min_qty']])) {
                throw ValidationException::withMessages([
                    "tiers.$index" => ['Two tiers cannot start at the same quantity.'],
                ]);
            }

            $seen[$tier['min_qty']] = true;
        }

        return $tiers;
    }

    /**
     * @param  list<array{min_qty: int, max_qty: int|null, unit_price: int}>  $tiers
     */
    private function writeTiers(TradeProduct $product, array $tiers, string $currency): void
    {
        $product->tiers()->delete();

        $exponent = TradeMoney::exponent($currency);

        foreach ($tiers as $tier) {
            $product->tiers()->create([
                ...$tier,
                'currency' => $currency,
                'currency_exponent' => $exponent,
            ]);
        }

        $prices = array_column($tiers, 'unit_price');

        $product->forceFill([
            'price_min' => $prices === [] ? null : min($prices),
            'price_max' => $prices === [] ? null : max($prices),
        ])->save();
    }

    private function assertOwned(TradeOrganization $organization, TradeProduct $product): void
    {
        if ((int) $product->organization_id !== (int) $organization->id) {
            abort(404);
        }
    }

    private function uniqueCategorySlug(string $slug, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug);
        $base = $base === '' ? 'category' : $base;

        $candidate = $base;
        $suffix = 2;

        while (TradeCategory::query()
            ->where('slug', $candidate)
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        $base = $base === '' ? 'product' : $base;

        $slug = $base;
        $suffix = 2;

        while (TradeProduct::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
