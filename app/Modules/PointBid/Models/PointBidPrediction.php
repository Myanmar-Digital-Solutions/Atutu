<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Crypt;

class PointBidPrediction extends Model
{
    public const TYPE_RANGE = 'range';

    public const TYPE_BINARY = 'binary';

    public const TYPE_SOLD_NOT_SOLD = 'sold_not_sold';

    public const TYPES = [
        self::TYPE_RANGE,
        self::TYPE_BINARY,
        self::TYPE_SOLD_NOT_SOLD,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_CLOSED,
        self::STATUS_SETTLED,
        self::STATUS_VOIDED,
    ];

    protected $table = 'pointbid_predictions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'marketplace_listing_id',
        'created_by',
        'type',
        'question',
        'threshold',
        'status',
        'closes_at',
        'settled_at',
        'hidden_price',
        'winning_option_id',
        'pool_points',
        'fee_points',
        'fee_bps',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'hidden_price_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'threshold' => 'integer',
            'closes_at' => 'datetime',
            'settled_at' => 'datetime',
            'winning_option_id' => 'integer',
            'pool_points' => 'integer',
            'fee_points' => 'integer',
            'fee_bps' => 'integer',
        ];
    }

    public function getHiddenPriceAttribute(): ?int
    {
        $encrypted = $this->attributes['hidden_price_encrypted'] ?? null;

        return $encrypted === null ? null : (int) Crypt::decryptString($encrypted);
    }

    public function setHiddenPriceAttribute(?int $value): void
    {
        $this->attributes['hidden_price_encrypted'] = $value === null
            ? null
            : Crypt::encryptString((string) $value);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(MarketplaceListing::class, 'marketplace_listing_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function options(): HasMany
    {
        return $this->hasMany(PointBidPredictionOption::class, 'pointbid_prediction_id')
            ->orderBy('position')
            ->orderBy('id');
    }

    public function stakes(): HasMany
    {
        return $this->hasMany(PointBidPredictionStake::class, 'pointbid_prediction_id');
    }

    public function winningOption(): HasOne
    {
        return $this->hasOne(PointBidPredictionOption::class, 'id', 'winning_option_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN
            && ($this->closes_at === null || $this->closes_at->isFuture());
    }

    public function isSettled(): bool
    {
        return $this->status === self::STATUS_SETTLED || $this->status === self::STATUS_VOIDED;
    }
}
