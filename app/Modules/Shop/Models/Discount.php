<?php

namespace App\Modules\Shop\Models;

use App\Modules\Shop\Models\Concerns\MatchesProductScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Discount extends Model
{
    use MatchesProductScope;

    public const TYPE_PERCENT = 'percent';

    public const TYPE_FIXED = 'fixed';

    public const TYPES = [self::TYPE_PERCENT, self::TYPE_FIXED];

    public const APPLIES_ALL = 'all';

    public const APPLIES_CATEGORY = 'category';

    public const APPLIES_PRODUCT = 'product';

    public const APPLIES_VENDOR = 'vendor';

    public const SCOPES = [
        self::APPLIES_ALL,
        self::APPLIES_CATEGORY,
        self::APPLIES_PRODUCT,
        self::APPLIES_VENDOR,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'type',
        'value',
        'min_subtotal',
        'max_discount',
        'applies_to',
        'shop_category_id',
        'product_id',
        'vendor_id',
        'priority',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'min_subtotal' => 'integer',
            'max_discount' => 'integer',
            'priority' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ShopCategory::class, 'shop_category_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('starts_at')
                ->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $query) => $query
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>=', $now));
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('priority')->orderBy('id');
    }

    public function isPercent(): bool
    {
        return $this->type === self::TYPE_PERCENT;
    }

    public function label(): string
    {
        return $this->isPercent()
            ? $this->value.'% off'
            : number_format($this->value).' off';
    }

    public function discountFor(int $eligibleAmount): int
    {
        if ($eligibleAmount <= 0) {
            return 0;
        }

        $amount = $this->isPercent()
            ? intdiv($eligibleAmount * min(100, max(0, $this->value)), 100)
            : min((int) $this->value, $eligibleAmount);

        if ($this->max_discount !== null) {
            $amount = min($amount, (int) $this->max_discount);
        }

        return max(0, $amount);
    }
}
