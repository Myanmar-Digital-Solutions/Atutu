<?php

namespace App\Modules\Mate\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Two people who both said yes.
 *
 * A match is a pair, not a direction, so it is keyed by `pair_key` built from the two ids in
 * ascending order — the same trick the chat module uses for its direct threads, which is why
 * a Mate match and a chat DM cannot disagree about who is paired with whom.
 */
class MateMatch extends Model
{
    public const SOURCES = ['soul', 'voice', 'room', 'feed'];

    protected $table = 'mate_matches';

    protected $fillable = [
        'lower_user_id',
        'higher_user_id',
        'pair_key',
        'source',
        'conversation_id',
        'is_archived',
        'first_message_at',
    ];

    protected function casts(): array
    {
        return [
            'is_archived' => 'boolean',
            'first_message_at' => 'datetime',
        ];
    }

    public function lower(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lower_user_id');
    }

    public function higher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'higher_user_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public static function pairKey(int $a, int $b): string
    {
        return 'mate:'.min($a, $b).'-'.max($a, $b);
    }

    public static function between(?int $a, ?int $b): ?self
    {
        if ($a === null || $b === null || $a === $b) {
            return null;
        }

        return self::query()->where('pair_key', self::pairKey($a, $b))->first();
    }

    /**
     * @return list<int> the other half of every pair this member is in
     */
    public static function peerIds(int $userId, bool $archived = false): array
    {
        return self::query()
            ->where('is_archived', $archived)
            ->where(fn ($query) => $query->where('lower_user_id', $userId)->orWhere('higher_user_id', $userId))
            ->orderByDesc('id')
            ->get()
            ->map(fn (self $match): int => (int) ($match->lower_user_id === $userId
                ? $match->higher_user_id
                : $match->lower_user_id))
            ->all();
    }

    public function otherUserId(int $userId): ?int
    {
        if ((int) $this->lower_user_id === $userId) {
            return (int) $this->higher_user_id;
        }

        return (int) $this->higher_user_id === $userId ? (int) $this->lower_user_id : null;
    }

    /**
     * The handle a matched peer is shown before their real name has been opened.
     */
    public function labelFor(int $viewerId): string
    {
        $peer = MateProfile::query()->where('user_id', $this->otherUserId($viewerId) ?? 0)->first();

        return (string) ($peer?->handle ?? ('mate-'.Str::random(4)));
    }
}
