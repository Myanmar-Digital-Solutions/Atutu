<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MingalarparRedemption extends Model
{
    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_VOIDED = 'voided';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'card_id',
        'user_id',
        'business_id',
        'partner_id',
        'offer_id',
        'tier_key',
        'tier_name',
        'bill_amount',
        'base_discount_percent',
        'bonus_discount_percent',
        'discount_percent',
        'discount_amount',
        'final_amount',
        'status',
        'verified_by_user_id',
        'note',
        'redeemed_at',
        'voided_at',
        'voided_by_user_id',
        'void_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bill_amount' => 'integer',
            'base_discount_percent' => 'integer',
            'bonus_discount_percent' => 'integer',
            'discount_percent' => 'integer',
            'discount_amount' => 'integer',
            'final_amount' => 'integer',
            'redeemed_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(MingalarparCard::class, 'card_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(MingalarparPartner::class, 'partner_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(MingalarparOffer::class, 'offer_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }

    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_CONFIRMED);
    }

    public function isVoided(): bool
    {
        return $this->status === self::STATUS_VOIDED;
    }
}
