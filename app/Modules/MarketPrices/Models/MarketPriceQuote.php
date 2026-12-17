<?php

namespace App\Modules\MarketPrices\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    protected $fillable = [
        'item_id',
        'business_id',
        'region',
        'price',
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
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'recorded_on' => 'date',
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
}
