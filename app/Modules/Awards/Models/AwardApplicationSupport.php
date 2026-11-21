<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member seconding somebody else's entry instead of filing a rival one.
 *
 * This table exists because the old fan-nomination path counted only new nominee rows
 * against a member's allowance, so supporting an already-suggested artist was free and
 * unlimited — which is exactly the direction a campaign pushes. One row per member per
 * entry, with a unique index behind it, is what makes "most nominated" mean anything.
 */
class AwardApplicationSupport extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'award_application_id',
        'user_id',
        'reason',
        'counted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'counted_at' => 'datetime',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(AwardApplication::class, 'award_application_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
