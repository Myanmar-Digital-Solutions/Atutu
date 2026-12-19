<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in the room's live scroll: a chat message, a gift, or a system notice.
 *
 * Party chat is ephemeral in feel but not in fact — the platform must be able to read a room
 * back after a report, which is why these rows are kept and pruned by a scheduled job rather
 * than never written at all.
 */
class MateRoomMessage extends Model
{
    public const KINDS = ['chat', 'gift', 'system', 'join', 'leave'];

    protected $table = 'mate_room_messages';

    protected $fillable = ['room_id', 'user_id', 'kind', 'body', 'gift_send_id'];

    protected function casts(): array
    {
        return [
            'gift_send_id' => 'integer',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MateRoom::class, 'room_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(MateProfile::class, 'user_id', 'user_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toClient(): array
    {
        $this->loadMissing('profile:id,user_id,handle,avatar_seed');

        return [
            'id' => (int) $this->id,
            'kind' => $this->kind,
            'body' => $this->body,
            'handle' => $this->profile?->handle,
            'avatar_seed' => (int) ($this->profile?->avatar_seed ?? 0),
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
