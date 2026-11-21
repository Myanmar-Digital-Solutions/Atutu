<?php

namespace App\Modules\Mingalarpar\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketOfferLocation extends Model
{
    protected $table = 'mingalarpar_market_offer_locations';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'offer_id',
        'location_id',
    ];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(MarketOffer::class, 'offer_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(MarketLocation::class, 'location_id');
    }
}
