<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class PointBidPrivateOffer extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SELECTED = 'selected';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_DECLINED = 'declined';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SELECTED,
        self::STATUS_COMPLETED,
        self::STATUS_WITHDRAWN,
        self::STATUS_DECLINED,
    ];

    protected $table = 'pointbid_private_offers';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'marketplace_listing_id',
        'user_id',
        'amount',
        'currency',
        'message',
        'status',
        'selected_at',
        'withdrawn_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'amount_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'selected_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * The sealed offer amount is only ever materialised in memory. It is not
     * an appended attribute, so model serialisation cannot leak it.
     */
    public function getAmountAttribute(): ?int
    {
        $encrypted = $this->attributes['amount_encrypted'] ?? null;

        return $encrypted === null ? null : (int) Crypt::decryptString($encrypted);
    }

    public function setAmountAttribute(?int $value): void
    {
        $this->attributes['amount_encrypted'] = $value === null
            ? null
            : Crypt::encryptString((string) $value);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(MarketplaceListing::class, 'marketplace_listing_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
