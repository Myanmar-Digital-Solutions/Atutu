<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketOfferView extends Model
{
    protected $table = 'mingalarpar_market_offer_views';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'offer_id',
        'viewed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'offer_id' => 'integer',
            'viewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(MarketOffer::class, 'offer_id');
    }

    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderByDesc('viewed_at')->orderByDesc('id');
    }
}
