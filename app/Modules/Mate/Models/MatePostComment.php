<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reply under a feed post, one level deep.
 *
 * `parent_id` exists so a conversation inside a comment thread can be quoted back to a
 * moderator, but the client renders two levels only: a stranger feed that nests eight deep is
 * unreadable on a phone.
 */
class MatePostComment extends Model
{
    public const STATUSES = ['live', 'hidden', 'removed'];

    protected $table = 'mate_post_comments';

    protected $fillable = ['post_id', 'user_id', 'parent_id', 'body', 'status'];

    public function post(): BelongsTo
    {
        return $this->belongsTo(MatePost::class, 'post_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(MateProfile::class, 'user_id', 'user_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toClient(): array
    {
        $this->loadMissing('profile:id,user_id,handle,avatar_seed');

        return [
            'id' => (int) $this->id,
            'parent_id' => $this->parent_id === null ? null : (int) $this->parent_id,
            'body' => $this->body,
            'handle' => $this->profile?->handle,
            'avatar_seed' => (int) ($this->profile?->avatar_seed ?? 0),
            'is_mine' => false,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
