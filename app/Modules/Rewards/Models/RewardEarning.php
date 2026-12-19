<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An in-store purchase a staff member recorded against a member's card. The
 * (user_id, source_reference) pair is what makes a retried award safe: the same
 * receipt can never earn twice.
 */
class RewardEarning extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'merchant_id',
        'outlet_id',
        'created_by',
        'amount',
        'points',
        'source_reference',
        'note',
        'earned_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'merchant_id' => 'integer',
            'outlet_id' => 'integer',
            'created_by' => 'integer',
            'amount' => 'integer',
            'points' => 'integer',
            'earned_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(RewardMerchant::class, 'merchant_id');
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(RewardOutlet::class, 'outlet_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}