<?php

namespace App\Modules\LostFound\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LostFoundPost extends Model
{
    public const TYPE_LOST = 'lost';

    public const TYPE_FOUND = 'found';

    public const TYPES = [self::TYPE_LOST, self::TYPE_FOUND];

    public const STATUS_OPEN = 'open';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_MATCHED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const CATEGORIES = [
        'documents',
        'electronics',
        'phone',
        'wallet',
        'keys',
        'bag',
        'jewelry',
        'clothing',
        'pet',
        'vehicle',
        'other',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'user_id',
        'type',
        'category',
        'title',
        'description',
        'location_label',
        'latitude',
        'longitude',
        'occurred_at',
        'reward_amount',
        'reward_currency',
        'reward_escrowed_at',
        'reward_escrow_transaction_id',
        'reward_released_at',
        'reward_refunded_at',
        'status',
        'accepted_claim_id',
        'photo_path',
        'contact_note',
        'views_count',
        'claims_count',
        'resolved_at',
        'cancelled_at',
        'expires_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'occurred_at' => 'date',
            'reward_amount' => 'integer',
            'reward_escrowed_at' => 'datetime',
            'reward_released_at' => 'datetime',
            'reward_refunded_at' => 'datetime',
            'accepted_claim_id' => 'integer',
            'views_count' => 'integer',
            'claims_count' => 'integer',
            'resolved_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expires_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(LostFoundClaim::class, 'post_id');
    }

    public function acceptedClaim(): BelongsTo
    {
        return $this->belongsTo(LostFoundClaim::class, 'accepted_claim_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    public function scopeClaimable(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_OPEN, self::STATUS_MATCHED]);
    }

    public function isLost(): bool
    {
        return $this->type === self::TYPE_LOST;
    }

    public function isFound(): bool
    {
        return $this->type === self::TYPE_FOUND;
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isMatched(): bool
    {
        return $this->status === self::STATUS_MATCHED;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isClosed(): bool
    {
        return in_array($this->status, [
            self::STATUS_COMPLETED,
            self::STATUS_CANCELLED,
            self::STATUS_EXPIRED,
        ], true);
    }

    public function hasHeldReward(): bool
    {
        return $this->reward_amount > 0
            && $this->reward_escrowed_at !== null
            && $this->reward_released_at === null
            && $this->reward_refunded_at === null;
    }

    public function canBeEdited(): bool
    {
        return $this->isOpen() && $this->accepted_claim_id === null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_OPEN => 'Open',
            self::STATUS_MATCHED => 'Claim accepted',
            self::STATUS_COMPLETED => 'Returned',
            self::STATUS_CANCELLED => 'Cancelled',
            self::STATUS_EXPIRED => 'Expired',
            default => ucfirst((string) $this->status),
        };
    }

    public function categoryLabel(): string
    {
        return ucfirst(str_replace('_', ' ', (string) $this->category));
    }
}
