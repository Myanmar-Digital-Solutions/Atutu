<?php

namespace App\Modules\MarketPrices\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A price the member follows, independent of whether they want to be told about it.
 */
class MarketPriceWatch extends Model
{
    protected $table = 'market_price_watch';

    protected $fillable = [
        'user_id',
        'item_id',
        'position',
        'notify',
        'last_notified_quote_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'notify' => 'boolean',
            'last_notified_quote_id' => 'integer',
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

    public function scopeNotifying(Builder $query): Builder
    {
        return $query->where('notify', true);
    }
}
