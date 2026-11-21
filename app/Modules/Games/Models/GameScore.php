<?php

namespace App\Modules\Games\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A number a member says they got.
 *
 * Atutu cannot watch somebody else's game, so this row starts as a claim and only
 * becomes a scoreboard entry — and an ATT payout — once a human has read the note and
 * the evidence. That distinction is the whole point of the `status` column.
 */
class GameScore extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_VERIFIED,
        self::STATUS_REJECTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'game_id',
        'user_id',
        'game_session_id',
        'metric',
        'value',
        'display',
        'evidence_url',
        'note',
        'status',
        'reviewed_by',
        'reviewed_at',
        'review_note',
        'reward_points',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'decimal:3',
            'reward_points' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Game, self>
     */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<GameSession, self>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(GameSession::class, 'game_session_id');
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_VERIFIED);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    /**
     * The figure as a reader wants it: no trailing zeroes, thousands where they help.
     */
    public function valueText(): string
    {
        $trimmed = rtrim(rtrim(number_format((float) $this->value, 3, '.', ','), '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    /**
     * The line a leaderboard or a profile shows, falling back to the plain figure when
     * the member did not describe it themselves.
     */
    public function line(): string
    {
        if (filled($this->display)) {
            return (string) $this->display;
        }

        $unit = filled($this->game?->score_unit) ? ' '.$this->game->score_unit : '';

        return $this->valueText().$unit;
    }
}
