<?php

namespace App\Modules\Live\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One viewer's touch of one broadcast — the row `views_count` is built from.
 */
class LiveViewEvent extends Model
{
    public const KIND_WATCH = 'watch';

    public const KIND_REPLAY = 'replay';

    public const KINDS = [self::KIND_WATCH, self::KIND_REPLAY];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'live_match_id',
        'user_id',
        'ip_hash',
        'kind',
    ];

    /**
     * @return BelongsTo<LiveMatch, self>
     */
    public function match(): BelongsTo
    {
        return $this->belongsTo(LiveMatch::class, 'live_match_id');
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
