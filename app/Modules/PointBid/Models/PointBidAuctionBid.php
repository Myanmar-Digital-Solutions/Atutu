<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointBidAuctionBid extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_OUTBID = 'outbid';

    public const STATUS_WON = 'won';

    public const STATUS_LOST = 'lost';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_OUTBID,
        self::STATUS_WON,
        self::STATUS_LOST,
        self::STATUS_VOIDED,
    ];

    public const KIND_BID = 'bid';

    public const KIND_BUY_NOW = 'buy_now';

    public const KINDS = [
        self::KIND_BID,
        self::KIND_BUY_NOW,
    ];

    protected $table = 'pointbid_auction_bids';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'pointbid_auction_id',
        'user_id',
        'amount',
        'kind',
        'status',
        'placed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'placed_at' => 'datetime',
        ];
    }

    public function auction(): BelongsTo
    {
        return $this->belongsTo(PointBidAuction::class, 'pointbid_auction_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
