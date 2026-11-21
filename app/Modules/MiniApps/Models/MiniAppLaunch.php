<?php

namespace App\Modules\MiniApps\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The last time one member opened one mini app.
 *
 * One row per member and app, rewritten on each launch, so "Jump back in" reads
 * as a set of habits rather than a click log and survives the member changing
 * device — which browser storage cannot.
 */
class MiniAppLaunch extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'slug',
        'launched_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'launched_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderByDesc('launched_at')->orderByDesc('id');
    }
}
