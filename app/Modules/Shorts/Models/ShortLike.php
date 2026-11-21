<?php

namespace App\Modules\Shorts\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member's tap on the heart.
 */
class ShortLike extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['short_id', 'user_id'];

    /**
     * @return BelongsTo<Short, self>
     */
    public function short(): BelongsTo
    {
        return $this->belongsTo(Short::class);
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
