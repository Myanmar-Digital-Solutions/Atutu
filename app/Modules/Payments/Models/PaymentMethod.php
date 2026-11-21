<?php

namespace App\Modules\Payments\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentMethod extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REVOKED = 'revoked';

    public const TYPE_CARD = 'card';

    public const TYPE_MOBILE_WALLET = 'mobile_wallet';

    public const TYPE_BANK = 'bank';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'type',
        'provider',
        'token',
        'brand',
        'last4',
        'holder_name',
        'exp_month',
        'exp_year',
        'is_default',
        'status',
        'receipt_path',
        'review_note',
        'reviewed_at',
        'reviewed_by',
        'metadata',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exp_month' => 'integer',
            'exp_year' => 'integer',
            'is_default' => 'boolean',
            'reviewed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isPendingReview(): bool
    {
        return $this->status === self::STATUS_PENDING_REVIEW;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    public static function requiresReview(string $type): bool
    {
        return in_array($type, [self::TYPE_MOBILE_WALLET, self::TYPE_BANK], true);
    }

    public function isExpired(): bool
    {
        if ($this->exp_year === null || $this->exp_month === null) {
            return false;
        }

        return now()->startOfMonth()->gt(
            now()->setDate($this->exp_year, $this->exp_month, 1)->startOfMonth(),
        );
    }

    public function label(): string
    {
        if ($this->type === self::TYPE_CARD) {
            return trim(($this->brand ?? 'Card').' •••• '.($this->last4 ?? '----'));
        }

        $name = $this->provider ?? $this->brand
            ?? ($this->type === self::TYPE_MOBILE_WALLET ? 'Mobile wallet' : 'Bank account');

        return $this->last4 === null ? $name : $name.' •••• '.$this->last4;
    }
}
