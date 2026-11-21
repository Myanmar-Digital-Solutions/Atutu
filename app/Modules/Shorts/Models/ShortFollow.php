<?php

namespace App\Modules\Shorts\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member follows a creator's clips, not their whole account — the graph the
 * Following rail and the `followers` visibility tier both hang off.
 */
class ShortFollow extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['follower_id', 'followed_id'];

    /**
     * @return BelongsTo<User, self>
     */
    public function follower(): BelongsTo
    {
        return $this->belongsTo(User::class, 'follower_id');
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function followed(): BelongsTo
    {
        return $this->belongsTo(User::class, 'followed_id');
    }

    public function scopeBetween(Builder $query, int|User $follower, int|User $followed): Builder
    {
        return $query->where('follower_id', $follower instanceof User ? $follower->id : $follower)
            ->where('followed_id', $followed instanceof User ? $followed->id : $followed);
    }
}
