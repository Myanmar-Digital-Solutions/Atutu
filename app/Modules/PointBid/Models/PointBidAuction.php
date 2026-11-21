<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Crypt;

class PointBidAuction extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_CLOSED,
        self::STATUS_SETTLED,
        self::STATUS_CANCELLED,
        self::STATUS_VOIDED,
    ];

    public const CLOSE_SOLD = 'sold';

    public const CLOSE_RESERVE_NOT_MET = 'reserve_not_met';

    public const CLOSE_NO_BIDS = 'no_bids';

    public const CLOSE_LISTING_UNAVAILABLE = 'listing_unavailable';

    public const CLOSE_TRANSACTION_CANCELLED = 'transaction_cancelled';

    public const CLOSE_CANCELLED_BY_SELLER = 'cancelled_by_seller';

    public const CLOSE_CANCELLED_BY_ADMIN = 'cancelled_by_admin';

    public const CLOSE_LISTING_STATUS = 'listing_status';

    public const CLOSE_BUY_NOW = 'buy_now';

    /**
     * @var list<string>
     */
    public const CLOSE_REASONS = [
        self::CLOSE_SOLD,
        self::CLOSE_BUY_NOW,
        self::CLOSE_RESERVE_NOT_MET,
        self::CLOSE_NO_BIDS,
        self::CLOSE_LISTING_UNAVAILABLE,
        self::CLOSE_TRANSACTION_CANCELLED,
        self::CLOSE_CANCELLED_BY_SELLER,
        self::CLOSE_CANCELLED_BY_ADMIN,
        self::CLOSE_LISTING_STATUS,
    ];

    protected $table = 'pointbid_auctions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'marketplace_listing_id',
        'seller_id',
        'status',
        'currency',
        'starting_bid',
        'min_increment',
        'reserve_price',
        'buy_now_price',
        'allow_buy_now',
        'starts_at',
        'ends_at',
        'current_bid',
        'current_bid_id',
        'winning_bid_id',
        'winner_id',
        'bids_count',
        'extension_count',
        'closed_at',
        'settled_at',
        'cancelled_at',
        'close_reason',
        'ending_notice_sent_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'reserve_price_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starting_bid' => 'integer',
            'min_increment' => 'integer',
            'buy_now_price' => 'integer',
            'allow_buy_now' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'current_bid' => 'integer',
            'current_bid_id' => 'integer',
            'winning_bid_id' => 'integer',
            'winner_id' => 'integer',
            'bids_count' => 'integer',
            'extension_count' => 'integer',
            'closed_at' => 'datetime',
            'settled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'ending_notice_sent_at' => 'datetime',
        ];
    }

    public function getReservePriceAttribute(): ?int
    {
        $encrypted = $this->attributes['reserve_price_encrypted'] ?? null;

        return $encrypted === null ? null : (int) Crypt::decryptString($encrypted);
    }

    public function setReservePriceAttribute(?int $value): void
    {
        $this->attributes['reserve_price_encrypted'] = $value === null
            ? null
            : Crypt::encryptString((string) $value);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(MarketplaceListing::class, 'marketplace_listing_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'winner_id');
    }

    public function bids(): HasMany
    {
        return $this->hasMany(PointBidAuctionBid::class, 'pointbid_auction_id')->latest('id');
    }

    public function currentBid(): BelongsTo
    {
        return $this->belongsTo(PointBidAuctionBid::class, 'current_bid_id');
    }

    public function winningBid(): BelongsTo
    {
        return $this->belongsTo(PointBidAuctionBid::class, 'winning_bid_id');
    }

    public function transaction(): HasOne
    {
        return $this->hasOne(PointBidPrivateTransaction::class, 'pointbid_auction_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN
            && ($this->starts_at === null || $this->starts_at->isPast())
            && $this->ends_at !== null
            && $this->ends_at->isFuture();
    }

    public function hasStarted(): bool
    {
        return $this->starts_at === null || $this->starts_at->isPast();
    }

    public function hasReserve(): bool
    {
        return $this->reserve_price !== null;
    }

    public function reserveMet(?int $bid = null): bool
    {
        $amount = $bid ?? (int) $this->current_bid;

        return $this->reserve_price === null || $amount >= (int) $this->reserve_price;
    }

    public function minimumNextBid(): int
    {
        return $this->current_bid === null
            ? (int) $this->starting_bid
            : (int) $this->current_bid + (int) $this->min_increment;
    }

    public function hasBuyNow(): bool
    {
        return (bool) $this->allow_buy_now && (int) $this->buy_now_price > 0;
    }

    /**
     * Buy Now is only reachable while the lot is open and the instant price
     * still beats the running bid, otherwise the seller would sell below the
     * price already on the table.
     */
    public function buyNowAvailable(): bool
    {
        return $this->hasBuyNow()
            && $this->isOpen()
            && (int) $this->buy_now_price > (int) ($this->current_bid ?? 0);
    }

    public function blocksBidAt(int $amount): bool
    {
        return $this->hasBuyNow() && $amount >= (int) $this->buy_now_price;
    }

    public function endsWithin(int $seconds): bool
    {
        return $this->isOpen()
            && $this->ends_at !== null
            && $this->ends_at->diffInSeconds(now(), true) <= $seconds
            && $this->ends_at->isFuture();
    }

    public function isSettled(): bool
    {
        return in_array($this->status, [
            self::STATUS_SETTLED,
            self::STATUS_CANCELLED,
            self::STATUS_VOIDED,
        ], true);
    }
}
