<?php

namespace App\Modules\Calls\Models;

use App\Modules\Calls\Support\CallPath;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Call extends Model
{
    public const STATUS_RINGING = 'ringing';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const MEDIA_AUDIO = 'audio';

    public const MEDIA_VIDEO = 'video';

    public const TYPE_DIRECT = 'direct';

    public const TYPE_GROUP = 'group';

    public const PARTICIPANT_INVITED = 'invited';

    public const PARTICIPANT_JOINED = 'joined';

    public const PARTICIPANT_DECLINED = 'declined';

    public const PARTICIPANT_LEFT = 'left';

    public const OUTCOME_LIVE = 'live';

    public const OUTCOME_ANSWERED = 'answered';

    public const OUTCOME_MISSED = 'missed';

    public const OUTCOME_DECLINED = 'declined';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'conversation_id',
        'type',
        'caller_id',
        'callee_id',
        'status',
        'media',
        'ended_reason',
        'answered_at',
        'ended_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
            'path_probe' => 'array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function caller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caller_id');
    }

    public function callee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'callee_id');
    }

    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'call_participants')
            ->withPivot(['status', 'joined_at', 'left_at'])
            ->withTimestamps();
    }

    public function isGroup(): bool
    {
        return $this->type === self::TYPE_GROUP;
    }

    /**
     * @return list<int>
     */
    public function participantIds(): array
    {
        return $this->participants()
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return list<int>
     */
    public function invitedUserIds(): array
    {
        return $this->participants()
            ->wherePivot('status', self::PARTICIPANT_INVITED)
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return list<int>
     */
    public function joinedUserIds(): array
    {
        return $this->participants()
            ->wherePivot('status', self::PARTICIPANT_JOINED)
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function participantStatus(int $userId): ?string
    {
        $participant = $this->participants()
            ->where('users.id', $userId)
            ->first();

        return $participant?->pivot?->status;
    }

    public function hasJoined(int $userId): bool
    {
        return $this->participantStatus($userId) === self::PARTICIPANT_JOINED;
    }

    public function isRinging(): bool
    {
        return $this->status === self::STATUS_RINGING;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isFinished(): bool
    {
        return $this->status === self::STATUS_ENDED;
    }

    public function isVideo(): bool
    {
        return $this->media === self::MEDIA_VIDEO;
    }

    /**
     * Whether the signalling saw the two phones reach each other without crossing the internet.
     * The label comes from `CallPath`, which weighs the host candidates, the egress addresses and
     * whatever the clients reported through `getStats()`.
     */
    public function staysOnLocalNetwork(): bool
    {
        return in_array((string) $this->media_path, CallPath::LAN_PATHS, true);
    }

    /**
     * The badge the client shows: a local call whose peers did not say they were on cellular.
     * A phone that never reported its interface leaves the radio unknown, which is honest, so a
     * call is only called Wi-Fi when some peer actually said Wi-Fi and none said cellular.
     */
    public function isWifiCall(): bool
    {
        return $this->staysOnLocalNetwork() && $this->overWifi() !== false;
    }

    public function overWifi(): ?bool
    {
        return CallPath::overWifi($this->probePeers());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function probePeers(): array
    {
        $raw = $this->path_probe;

        return array_values(array_filter(is_array($raw['peers'] ?? null) ? $raw['peers'] : [], 'is_array'));
    }

    public function hasParticipant(int $userId): bool
    {
        if ($this->caller_id === $userId || $this->callee_id === $userId) {
            return true;
        }

        return $this->participants()->where('users.id', $userId)->exists();
    }

    public function durationSeconds(): ?int
    {
        if ($this->answered_at === null) {
            return null;
        }

        return (int) $this->answered_at->diffInSeconds($this->ended_at ?? now());
    }

    /**
     * How a call that is already over ended, the same way for every participant,
     * so a broadcast payload cannot carry a different verdict than the list.
     */
    public function outcome(): string
    {
        if (! $this->isFinished()) {
            return self::OUTCOME_LIVE;
        }

        if ($this->answered_at !== null) {
            return self::OUTCOME_ANSWERED;
        }

        return $this->wasDeclined() ? self::OUTCOME_DECLINED : self::OUTCOME_MISSED;
    }

    private function wasDeclined(): bool
    {
        if ($this->ended_reason === 'rejected') {
            return true;
        }

        if (! $this->isGroup() || $this->ended_reason !== 'no_answer') {
            return false;
        }

        return $this->participants
            ->reject(fn ($user) => $user->id === $this->caller_id)
            ->isNotEmpty()
            && $this->participants->every(
                fn ($user) => $user->id === $this->caller_id
                    || $user->pivot?->status === self::PARTICIPANT_DECLINED,
            );
    }

    public function otherUserId(int $userId): ?int
    {
        if ($this->isGroup()) {
            return null;
        }

        return $this->caller_id === $userId ? $this->callee_id : $this->caller_id;
    }

    /**
     * @return list<int>
     */
    public function otherJoinedUserIds(int $userId): array
    {
        return array_values(array_filter(
            $this->joinedUserIds(),
            fn (int $id) => $id !== $userId,
        ));
    }
}
