<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A seat in a party room.
 *
 * Leaving writes `left_at` instead of deleting the row, so a room can still answer who was
 * listening when a gift was sent, and re-joining reclaims the same seat rather than creating a
 * second one that would double the headcount.
 */
class MateRoomMember extends Model
{
    protected $table = 'mate_room_members';

    protected $fillable = [
        'room_id',
        'user_id',
        'role',
        'mic_state',
        'invited_by',
        'joined_at',
        'left_at',
        'speak_seconds',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'left_at' => 'datetime',
            'speak_seconds' => 'integer',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MateRoom::class, 'room_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(MateProfile::class, 'user_id', 'user_id');
    }

    public function isSpeaking(): bool
    {
        return $this->left_at === null
            && in_array($this->role, ['owner', 'host', 'speaker'], true)
            && $this->mic_state === 'on';
    }

    /**
     * @return array<string, mixed>
     */
    public function toClient(bool $canModerate = false): array
    {
        $this->loadMissing('profile.user:id,name,avatar_url');
        $profile = $this->profile;

        return [
            'user_id' => $canModerate ? (int) $this->user_id : null,
            'handle' => $profile?->handle,
            'display_name' => $canModerate ? ($this->user?->name ?? $profile?->handle) : $profile?->handle,
            'avatar_url' => $canModerate ? $this->user?->avatar_url : null,
            'avatar_seed' => (int) ($profile?->avatar_seed ?? 0),
            'avatar_equipped' => (array) ($profile?->avatar_equipped ?? []),
            'role' => $this->role,
            'mic' => $this->mic_state,
            'is_active' => $this->left_at === null,
            'joined_at' => $this->joined_at?->toIso8601String(),
        ];
    }
}
