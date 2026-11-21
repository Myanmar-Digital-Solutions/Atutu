<?php

namespace App\Modules\Mingalarpar\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketOfferMedia extends Model
{
    protected $table = 'mingalarpar_market_offer_media';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'offer_id',
        'url',
        'type',
        'alt',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'offer_id' => 'integer',
            'position' => 'integer',
        ];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(MarketOffer::class, 'offer_id');
    }
}
