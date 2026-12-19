<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One like on one feed post, and the unique index that makes a double tap idempotent.
 */
class MatePostLike extends Model
{
    protected $table = 'mate_post_likes';

    protected $fillable = ['post_id', 'user_id'];

    public function post(): BelongsTo
    {
        return $this->belongsTo(MatePost::class, 'post_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
