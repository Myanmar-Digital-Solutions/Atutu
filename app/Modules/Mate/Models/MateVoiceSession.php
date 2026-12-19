<?php

namespace App\Modules\Mate\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The voice game: two strangers, one short timer, no face.
 *
 * The row is the queue and the receipt at once. `waiting` means someone is standing in line
 * for a partner; `live` means the timer is running; `ended` carries how much of the budget was
 * actually used and why it stopped, which is the only way a support question about a call that
 * "cut off early" can be answered.
 */
class MateVoiceSession extends Model
{
    public const MODES = ['speed', 'open'];

    public const STATUSES = ['waiting', 'claimed', 'live', 'ended', 'expired', 'cancelled'];

    public const END_REASONS = [
        'timer', 'hang_up', 'left', 'no_answer', 'partner_left', 'moderated', 'error',
    ];

    protected $table = 'mate_voice_sessions';

    protected $fillable = [
        'initiator_user_id',
        'responder_user_id',
        'mode',
        'status',
        'seconds_limit',
        'claimed_at',
        'started_at',
        'ended_at',
        'seconds_used',
        'call_id',
        'conversation_id',
        'end_reason',
    ];

    protected function casts(): array
    {
        return [
            'claimed_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'seconds_limit' => 'integer',
            'seconds_used' => 'integer',
        ];
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiator_user_id');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responder_user_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['waiting', 'claimed', 'live'], true);
    }

    /**
     * Seconds left on the clock, clamped so a stale row never counts down past zero.
     */
    public function secondsLeft(?Carbon $now = null): int
    {
        if ($this->status !== 'live' || $this->started_at === null) {
            return 0;
        }

        $elapsed = (int) ($now ?? Carbon::now())->diffInSeconds($this->started_at, false) * -1;

        return max(0, (int) $this->seconds_limit - max(0, $elapsed));
    }

    /**
     * The partner on the other side of this session, from the caller's seat.
     */
    public function peerId(int $userId): ?int
    {
        if ((int) $this->initiator_user_id === $userId) {
            return $this->responder_user_id === null ? null : (int) $this->responder_user_id;
        }

        return (int) $this->responder_user_id === $userId ? (int) $this->initiator_user_id : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toClient(int $viewerId, ?MateProfile $peer = null): array
    {
        return [
            'id' => (int) $this->id,
            'mode' => $this->mode,
            'status' => $this->status,
            'seconds_limit' => (int) $this->seconds_limit,
            'seconds_left' => $this->secondsLeft(),
            'end_reason' => $this->end_reason,
            'peer' => $peer?->toStrangerCard((bool) $this->conversation_id),
            'can_chat' => $this->conversation_id !== null,
            'is_mine' => in_array($viewerId, [(int) $this->initiator_user_id, (int) $this->responder_user_id], true),
        ];
    }
}
