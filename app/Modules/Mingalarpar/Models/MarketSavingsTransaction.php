<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketSavingsTransaction extends Model
{
    protected $table = 'mingalarpar_market_savings_transactions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'redemption_id',
        'merchant_id',
        'offer_id',
        'amount',
        'currency',
        'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'redemption_id' => 'integer',
            'merchant_id' => 'integer',
            'offer_id' => 'integer',
            'amount' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function redemption(): BelongsTo
    {
        return $this->belongsTo(MarketRedemption::class, 'redemption_id');
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(MarketMerchant::class, 'merchant_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(MarketOffer::class, 'offer_id');
    }
}
