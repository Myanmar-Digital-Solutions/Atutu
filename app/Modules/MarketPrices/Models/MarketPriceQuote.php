<?php

namespace App\Modules\MarketPrices\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class MarketPriceQuote extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const SOURCE_SEED = 'seed';

    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_IMPORT = 'import';

    public const SOURCE_USER = 'user';

    public const SOURCE_HARVEST = 'harvest';

    /** Written by `prices:derive` from the world spot rate and the dollar price, never reported. */
    public const SOURCE_DERIVED = 'derive';

    protected $fillable = [
        'item_id',
        'business_id',
        'region',
        'price',
        'sell_price',
        'shop_name',
        'latitude',
        'longitude',
        'source',
        'status',
        'submitted_by',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'note',
        'recorded_on',
        'recorded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'sell_price' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'recorded_on' => 'date',
            'recorded_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MarketPriceItem::class, 'item_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVED);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function sourceLabel(): string
    {
        return (string) config('market_prices.sources.'.$this->source, ucfirst((string) $this->source));
    }

    /**
     * When this reading was taken, on the market's own clock.
     *
     * Feeds that stamp an instant win over the day they were recorded on, because
     * "changed since the last update" is a statement about readings, not about
     * midnights. Both shapes are returned in Myanmar time so a day-only row and an
     * intraday row can be compared as strings without one of them silently being an
     * offset of the other, and so a bare day reads as that day in Yangon rather than
     * as midnight UTC, which is six and a half hours into the same day locally.
     */
    public function readingAt(): ?Carbon
    {
        $zone = (string) config('market_prices.timezone', 'Asia/Yangon');

        if ($this->recorded_at !== null) {
            return $this->recorded_at->copy()->timezone($zone);
        }

        return $this->recorded_on === null ? null : Carbon::parse($this->recorded_on->toDateString(), $zone);
    }
}
