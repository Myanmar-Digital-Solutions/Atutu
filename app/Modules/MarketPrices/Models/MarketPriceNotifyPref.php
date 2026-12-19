<?php

namespace App\Modules\MarketPrices\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A switch that says which price movements may reach a member at all.
 *
 * Alerts and watches are both "follow this price", but neither is "shout about it":
 * a member can pin eight currencies and still want the yen quiet. The row records the
 * choice rather than its absence, so switching a category back on after the global
 * mute reads as `enabled = true` instead of a deleted row that means nothing.
 */
class MarketPriceNotifyPref extends Model
{
    public const SCOPE_GLOBAL = 'global';

    public const SCOPE_CATEGORY = 'category';

    public const GLOBAL_KEY = '*';

    protected $table = 'market_price_notify_prefs';

    protected $fillable = [
        'user_id',
        'scope',
        'key',
        'enabled',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
