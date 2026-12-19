<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A price the shop agrees to for a while. Two shapes share this table because both answer
 * the same question — "what does this cost right now" — before a wallet is touched:
 *
 * - `free_day` names a weekday (Friday, in the published offer) and lifts the price of
 *   every eligible title to zero for that day, without an editor scheduling 52 rows.
 * - `price` puts a number on one title between two dates, which is how a launch or a
 *   festival discount looks.
 *
 * Nothing here rewrites `products.price`. The live price stays the shop's single source, and
 * this is the overlay applied on top of it at the moment of purchase, so a discount expires
 * on its own instead of needing someone to remember the original back.
 */
class EBookPromotion extends Model
{
    public const KIND_FREE_DAY = 'free_day';

    public const KIND_PRICE = 'price';

    public const KINDS = [self::KIND_FREE_DAY, self::KIND_PRICE];

    protected $table = 'ebook_promotions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kind',
        'product_id',
        'weekday',
        'starts_at',
        'ends_at',
        'price',
        'title',
        'title_my',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'weekday' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'price' => 'integer',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }

    public function isOn(?int $weekday = null): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->kind === self::KIND_FREE_DAY) {
            $weekday ??= (int) now()->dayOfWeek;

            // A row with no weekday is open every day, matching the query the shelf is built with.
            return $this->weekday === null || (int) $this->weekday === $weekday;
        }

        if ($this->starts_at !== null && $this->starts_at->isFuture()) {
            return false;
        }

        return $this->ends_at === null || $this->ends_at->isFuture();
    }

    /**
     * Is this title free right now? Every free-day row names a title, which is deliberate:
     * an unscoped "everything free Friday" switch is one typo away from giving the catalogue
     * away, and a curated list is what the storefront actually promises.
     */
    public static function openTo(Product $product, ?DateTimeInterface $now = null): bool
    {
        if (! config('atutu.ebooks.free_day.enabled', true)) {
            return false;
        }

        $weekday = (int) ($now === null ? now() : Carbon::instance($now))->dayOfWeek;

        return static::query()
            ->where('kind', self::KIND_FREE_DAY)
            ->live()
            ->where('product_id', $product->id)
            ->where(fn (Builder $q) => $q->whereNull('weekday')->orWhere('weekday', $weekday))
            ->exists();
    }

    /**
     * The Friday shelf: everything the schedule opens today, cheapest-looking first.
     *
     * @return Collection<int, Product>
     */
    public static function freeToday(int $limit = 20): Collection
    {
        $ids = static::todayRows()->pluck('product_id')->unique()->values();

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return Product::query()
            ->whereIn('id', $ids)
            ->where('product_type', Product::TYPE_EBOOK)
            ->where('is_active', true)
            ->orderByRaw('CASE WHEN sale_price > 0 THEN sale_price ELSE price END ASC')
            ->limit($limit)
            ->get();
    }

    /**
     * @return Collection<int, self>
     */
    public static function todayRows(): Collection
    {
        if (! config('atutu.ebooks.free_day.enabled', true)) {
            return new Collection;
        }

        $weekday = (int) now()->dayOfWeek;

        return static::query()
            ->where('kind', self::KIND_FREE_DAY)
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('weekday')->orWhere('weekday', $weekday))
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    /**
     * The advertised free weekday as a localized-ish label, so a shell can say "Free Friday"
     * without each client re-deriving which number 5 means.
     */
    public static function freeDayLabel(): string
    {
        return [
            'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday',
        ][max(0, min(6, (int) config('atutu.ebooks.free_day.weekday', 5)))];
    }

    /**
     * Which of these titles the schedule opens today, in one query, so a shelf of forty
     * books costs one round trip instead of forty.
     *
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public static function openIds(array $productIds, ?int $weekday = null): array
    {
        if ($productIds === [] || ! config('atutu.ebooks.free_day.enabled', true)) {
            return [];
        }

        $weekday ??= (int) now()->dayOfWeek;

        return static::query()
            ->where('kind', self::KIND_FREE_DAY)
            ->live()
            ->whereIn('product_id', $productIds)
            ->where(fn (Builder $q) => $q->whereNull('weekday')->orWhere('weekday', $weekday))
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * A price the schedule puts on this title right now, or null to keep the listed one.
     */
    public static function priceFor(Product $product): ?int
    {
        $row = static::query()
            ->where('kind', self::KIND_PRICE)
            ->live()
            ->where('product_id', $product->id)
            ->whereNotNull('price')
            ->latest('id')
            ->first();

        return $row === null ? null : max(0, (int) $row->price);
    }

    /**
     * Scheduled prices for a page of titles at once. The newest row wins, which is what an
     * editor overriding their own earlier discount expects.
     *
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    public static function priceMap(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $map = [];

        foreach (static::query()->where('kind', self::KIND_PRICE)->live()->whereIn('product_id', $productIds)->orderBy('id')->get() as $row) {
            $map[(int) $row->product_id] = max(0, (int) $row->price);
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'id' => (int) $this->id,
            'kind' => $this->kind,
            'product_id' => $this->product_id === null ? null : (int) $this->product_id,
            'weekday' => $this->weekday === null ? null : (int) $this->weekday,
            'price' => $this->price === null ? null : (int) $this->price,
            'title' => $this->title,
            'title_my' => $this->title_my,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
        ];
    }
}
