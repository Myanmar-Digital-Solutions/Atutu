<?php

namespace App\Modules\Economy\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Opt-in presentation of a member's earnings. The amount itself is never
 * stored here: it is derived from the wallet ledger on read so the income
 * hub can never disagree with the money.
 */
class IncomeProfile extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'headline',
        'categories',
        'is_public',
        'show_amounts',
        'monthly_goal',
        'currency',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'categories' => 'array',
            'is_public' => 'boolean',
            'show_amounts' => 'boolean',
            'monthly_goal' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
