<?php

namespace App\Modules\Shorts\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One open of one clip — the ledger `views_count` is built from, and the source of
 * the completion signal that keeps a skimmed clip out of the trending rail.
 */
class ShortViewEvent extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['short_id', 'user_id', 'ip_hash', 'completed'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'completed' => 'boolean',
        ];
    }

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
