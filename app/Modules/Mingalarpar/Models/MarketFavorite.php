<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketFavorite extends Model
{
    protected $table = 'mingalarpar_market_favorites';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'offer_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(MarketOffer::class, 'offer_id');
    }
}
