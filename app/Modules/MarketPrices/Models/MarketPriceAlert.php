<?php

namespace App\Modules\MarketPrices\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketPriceAlert extends Model
{
    public const DIRECTION_ANY = 'any';

    public const DIRECTION_UP = 'up';

    public const DIRECTION_DOWN = 'down';

    public const REGION_ALL = 'all';

    protected $fillable = [
        'user_id',
        'item_id',
        'region',
        'direction',
        'threshold_percent',
        'is_active',
        'last_notified_at',
        'last_notified_quote_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'threshold_percent' => 'integer',
            'is_active' => 'boolean',
            'last_notified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MarketPriceItem::class, 'item_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
