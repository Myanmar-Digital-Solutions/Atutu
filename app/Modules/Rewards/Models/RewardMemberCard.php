<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The physical City Rewards card. A number is issued once and then suspended or
 * replaced, so the replacement points back at the card it supersedes.
 */
class RewardMemberCard extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_REPLACED = 'replaced';

    public const STATUS_REVOKED = 'revoked';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_REPLACED,
        self::STATUS_REVOKED,
    ];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'card_number',
        'status',
        'qr_payload',
        'replaced_by_id',
        'issued_at',
        'suspended_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'replaced_by_id' => 'integer',
            'issued_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function superseded(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * @param  Builder<RewardMemberCard>  $query
     * @return Builder<RewardMemberCard>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }
}