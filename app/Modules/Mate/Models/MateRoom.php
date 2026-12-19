<?php

namespace App\Modules\Mate\Models;

use App\Modules\Mate\Support\MateMedia;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A party room: a topic, a handful of microphones, and everyone else listening.
 *
 * The room is not a chat group. Chat groups are persistent and owned by a business or a
 * friend circle; a party room is a thing someone opens for an evening, and the transcript
 * surviving after they leave is what makes a gift dispute readable a month later.
 */
class MateRoom extends Model
{
    public const VISIBILITY = ['public', 'invite'];

    /** Mirrors the columns' 12-character role and mic_state fields. */
    public const ROLES = ['owner', 'host', 'speaker', 'listener'];

    public const MIC_STATES = ['off', 'on', 'pending'];

    protected $table = 'mate_rooms';

    protected $fillable = [
        'owner_user_id',
        'title',
        'topic',
        'cover_path',
        'capacity',
        'is_open',
        'visibility',
        'tags',
        'last_active_at',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'is_open' => 'boolean',
            'capacity' => 'integer',
            'peak_listeners' => 'integer',
            'gifts_total' => 'integer',
            'last_active_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function ownerProfile(): BelongsTo
    {
        return $this->belongsTo(MateProfile::class, 'owner_user_id', 'user_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(MateRoomMember::class, 'room_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MateRoomMessage::class, 'room_id');
    }

    public function gifts(): HasMany
    {
        return $this->hasMany(MateGiftSend::class, 'room_id');
    }

    public function isOpen(): bool
    {
        return (bool) $this->is_open;
    }

    /**
     * @return list<MateRoomMember>
     */
    public function activeMembers(): array
    {
        return $this->members()
            ->whereNull('left_at')
            ->orderByRaw("case role when 'owner' then 0 when 'host' then 1 when 'speaker' then 2 else 3 end")
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function speakerCount(): int
    {
        return $this->members()->whereNull('left_at')->whereIn('role', ['owner', 'host', 'speaker'])->count();
    }

    public function listenerCount(): int
    {
        return $this->members()->whereNull('left_at')->where('role', 'listener')->count();
    }

    public function seatsLeft(): int
    {
        return max(0, (int) $this->capacity - $this->members()->whereNull('left_at')->count());
    }

    public function mayManage(?int $userId): bool
    {
        if ($userId === null) {
            return false;
        }

        if ((int) $this->owner_user_id === $userId) {
            return true;
        }

        return $this->members()->where('user_id', $userId)->whereNull('left_at')->where('role', 'host')->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function toCard(?int $viewerId = null): array
    {
        $this->loadMissing('ownerProfile.user:id,name,avatar_url');
        $profile = $this->ownerProfile;
        $mine = $viewerId !== null && (int) $this->owner_user_id === $viewerId;

        return [
            'id' => (int) $this->id,
            'title' => $this->title,
            'topic' => $this->topic,
            'tags' => array_slice((array) ($this->tags ?? []), 0, 4),
            'cover_url' => $this->cover_path === null ? null : MateMedia::url($this->cover_path),
            'capacity' => (int) $this->capacity,
            'speakers' => $this->speakerCount(),
            'listeners' => $this->listenerCount(),
            'is_open' => $this->isOpen(),
            'visibility' => $this->visibility,
            'gifts' => (int) $this->gifts_total,
            'is_mine' => $mine,
            'owner' => $profile === null ? null : [
                'handle' => $profile->handle,
                'avatar_seed' => (int) $profile->avatar_seed,
                'is_vip' => $profile->isVip(),
            ],
            'last_active' => $this->last_active_at?->toIso8601String(),
        ];
    }
}
