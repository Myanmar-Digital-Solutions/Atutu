<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketSavings extends Model
{
    protected $table = 'mingalarpar_market_savings';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'lifetime_saved',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'lifetime_saved' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(MarketSavingsTransaction::class, 'user_id', 'user_id');
    }
}
