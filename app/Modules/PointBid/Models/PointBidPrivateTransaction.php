<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class PointBidPrivateTransaction extends Model
{
    public const STATUS_AWAITING = 'awaiting_confirmation';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_AWAITING,
        self::STATUS_CONFIRMED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    protected $table = 'pointbid_private_transactions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'marketplace_listing_id',
        'pointbid_private_offer_id',
        'pointbid_auction_id',
        'seller_id',
        'buyer_id',
        'status',
        'final_price',
        'currency',
        'commission_bps',
        'commission_amount',
        'seller_confirmed_at',
        'buyer_confirmed_at',
        'confirmation_deadline',
        'confirmed_at',
        'cancelled_at',
        'cancel_reason',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'final_price_encrypted',
        'commission_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'commission_bps' => 'integer',
            'seller_confirmed_at' => 'datetime',
            'buyer_confirmed_at' => 'datetime',
            'confirmation_deadline' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function getFinalPriceAttribute(): ?int
    {
        $encrypted = $this->attributes['final_price_encrypted'] ?? null;

        return $encrypted === null ? null : (int) Crypt::decryptString($encrypted);
    }

    public function setFinalPriceAttribute(?int $value): void
    {
        $this->attributes['final_price_encrypted'] = $value === null
            ? null
            : Crypt::encryptString((string) $value);
    }

    public function getCommissionAmountAttribute(): ?int
    {
        $encrypted = $this->attributes['commission_encrypted'] ?? null;

        return $encrypted === null ? null : (int) Crypt::decryptString($encrypted);
    }

    public function setCommissionAmountAttribute(?int $value): void
    {
        $this->attributes['commission_encrypted'] = $value === null
            ? null
            : Crypt::encryptString((string) $value);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(MarketplaceListing::class, 'marketplace_listing_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(PointBidPrivateOffer::class, 'pointbid_private_offer_id');
    }

    public function auction(): BelongsTo
    {
        return $this->belongsTo(PointBidAuction::class, 'pointbid_auction_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(PointBidHiddenPriceEntry::class, 'pointbid_private_transaction_id')->orderBy('id');
    }

    public function isAwaitingConfirmation(): bool
    {
        return $this->status === self::STATUS_AWAITING;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    public function isParticipant(User $user): bool
    {
        return $user->id === $this->seller_id || $user->id === $this->buyer_id;
    }

    public function deadlinePassed(): bool
    {
        return $this->confirmation_deadline !== null
            && $this->confirmation_deadline->isPast();
    }
}
