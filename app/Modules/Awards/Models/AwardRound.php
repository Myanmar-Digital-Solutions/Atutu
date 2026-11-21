<?php

namespace App\Modules\Awards\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class AwardRound extends Model
{
    public const KIND_NOMINATION = 'nomination';

    public const KIND_VOTE = 'vote';

    public const KIND_FINAL = 'final';

    public const KINDS = [
        self::KIND_NOMINATION,
        self::KIND_VOTE,
        self::KIND_FINAL,
    ];

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_LOCKED = 'locked';

    public const STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_OPEN,
        self::STATUS_CLOSED,
        self::STATUS_LOCKED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'award_edition_id',
        'award_category_id',
        'name',
        'kind',
        'starts_at',
        'ends_at',
        'free_votes_per_member',
        'free_votes_per_day',
        'boost_allowed',
        'max_boost_per_member',
        'votes_per_att',
        'weight_multiplier',
        'status',
        'results_locked_at',
        'revealed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'results_locked_at' => 'datetime',
            'revealed_at' => 'datetime',
            'free_votes_per_member' => 'integer',
            'free_votes_per_day' => 'integer',
            'boost_allowed' => 'boolean',
            'max_boost_per_member' => 'integer',
            'votes_per_att' => 'integer',
            'weight_multiplier' => 'integer',
        ];
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(AwardEdition::class, 'award_edition_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AwardCategory::class, 'award_category_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(AwardVote::class, 'award_round_id');
    }

    public function juryScores(): HasMany
    {
        return $this->hasMany(AwardJuryScore::class, 'award_round_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    /**
     * A round is running when the operator says so and the clock agrees. The status
     * column stays authoritative so a round can be pulled early without editing dates.
     */
    public function isOpen(?Carbon $at = null): bool
    {
        $at ??= now();

        if ($this->status !== self::STATUS_OPEN) {
            return false;
        }

        if ($this->starts_at !== null && $at->lt($this->starts_at)) {
            return false;
        }

        return $this->ends_at === null || $at->lt($this->ends_at);
    }

    /**
     * Free votes a member still holds for one nominee in this round.
     *
     * `free_votes_per_day` narrows the total allowance down to a daily one when set,
     * which is how a week-long vote allows one ballot a day instead of one in total.
     */
    public function freeAllowance(): int
    {
        return $this->free_votes_per_day > 0
            ? min($this->free_votes_per_member, $this->free_votes_per_day)
            : $this->free_votes_per_member;
    }

    public function pricesBoosts(): bool
    {
        return $this->boost_allowed && $this->votes_per_att > 0;
    }
}
