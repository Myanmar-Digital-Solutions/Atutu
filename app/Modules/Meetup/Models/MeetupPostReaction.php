<?php

namespace App\Modules\Meetup\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetupPostReaction extends Model
{
    public const REACTION_LIKE = 'like';

    public const REACTION_YES = 'yes';

    public const REACTION_FIRE = 'fire';

    /**
     * @var list<string>
     */
    public const REACTIONS = [
        self::REACTION_LIKE,
        self::REACTION_YES,
        self::REACTION_FIRE,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = ['post_id', 'user_id', 'reaction'];

    public function post(): BelongsTo
    {
        return $this->belongsTo(MeetupPost::class, 'post_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
