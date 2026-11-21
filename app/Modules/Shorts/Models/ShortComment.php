<?php

namespace App\Modules\Shorts\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A reply under a clip.
 */
class ShortComment extends Model
{
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = ['short_id', 'user_id', 'body'];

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
