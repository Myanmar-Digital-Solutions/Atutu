<?php

namespace App\Modules\Live\Models;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One broadcast: a fixture, a fight card or a pay-per-view, plus the broadcaster's feed
 * the hub points at and the window it is on air for.
 */
class LiveMatch extends Model
{
    use SoftDeletes;

    public const SPORT_FOOTBALL = 'football';

    public const SPORT_BASKETBALL = 'basketball';

    public const SPORT_BOXING = 'boxing';

    public const SPORT_MMA = 'mma';

    public const SPORT_UFC = 'ufc';

    public const SPORT_LETHWEI = 'lethwei';

    public const SPORT_ESPORTS = 'esports';

    public const SPORT_TENNIS = 'tennis';

    public const SPORT_CRICKET = 'cricket';

    public const SPORT_OTHER = 'other';

    public const SPORTS = [
        self::SPORT_FOOTBALL,
        self::SPORT_BASKETBALL,
        self::SPORT_BOXING,
        self::SPORT_MMA,
        self::SPORT_UFC,
        self::SPORT_LETHWEI,
        self::SPORT_ESPORTS,
        self::SPORT_TENNIS,
        self::SPORT_CRICKET,
        self::SPORT_OTHER,
    ];

    /** Combat sports still show a score, but it is rounds or a decision, not goals. */
    public const COMBAT_SPORTS = [
        self::SPORT_BOXING,
        self::SPORT_MMA,
        self::SPORT_UFC,
        self::SPORT_LETHWEI,
    ];

    public const FEED_YOUTUBE = 'youtube';

    public const FEED_FACEBOOK = 'facebook';

    public const FEED_HLS = 'hls';

    public const FEED_EMBED = 'embed';

    public const FEED_KINDS = [
        self::FEED_YOUTUBE,
        self::FEED_FACEBOOK,
        self::FEED_HLS,
        self::FEED_EMBED,
    ];

    public const ACCESS_FREE = 'free';

    public const ACCESS_MEMBERS = 'members';

    public const ACCESS_LEVELS = [
        self::ACCESS_FREE,
        self::ACCESS_MEMBERS,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_ARCHIVED,
    ];

    public const STATE_NONE = 'none';

    public const STATE_SCHEDULED = 'scheduled';

    public const STATE_LIVE = 'live';

    public const STATE_RESULT = 'result';

    public const STATE_REPLAY = 'replay';

    protected $fillable = [
        'slug',
        'title',
        'title_myanmar',
        'sport',
        'competition',
        'stage',
        'contestant_a',
        'contestant_b',
        'score_a',
        'score_b',
        'result_note',
        'venue',
        'city',
        'timezone',
        'starts_at',
        'ends_at',
        'feed_url',
        'feed_kind',
        'broadcaster_name',
        'replay_url',
        'access',
        'booking_event_id',
        'cover_image_url',
        'status',
        'is_featured',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score_a' => 'integer',
            'score_b' => 'integer',
            'views_count' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_featured' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<BookingEvent, self>
     */
    public function bookingEvent(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'booking_event_id');
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeForSport(Builder $query, ?string $sport): Builder
    {
        return $sport === null || $sport === '' || $sport === 'all'
            ? $query
            : $query->where('sport', $sport);
    }

    /**
     * Inside the broadcast window, feed published. This is the on-air rail the hub
     * leads with, so it deliberately ignores whether the result has been typed in.
     *
     * A match with no listed whistle is held to the same sport-length window
     * `assumedEnd()` gives it: a rail that only empties when somebody edits a column
     * would still be shouting LIVE two days after the final whistle.
     */
    public function scopeOnAir(Builder $query, ?Carbon $at = null): Builder
    {
        $at = $at ?? now();
        [$combatCut, $normalCut] = self::windowCuts($at);

        return $query->published()
            ->whereNotNull('feed_url')
            ->where('starts_at', '<=', $at)
            ->where(function (Builder $inner) use ($at, $combatCut, $normalCut): void {
                $inner->where('ends_at', '>=', $at)
                    ->orWhere(function (Builder $open) use ($combatCut, $normalCut): void {
                        $open->whereNull('ends_at')
                            ->where(function (Builder $bySport) use ($combatCut, $normalCut): void {
                                $bySport->whereIn('sport', self::COMBAT_SPORTS)
                                    ->where('starts_at', '>=', $combatCut)
                                    ->orWhere(function (Builder $other) use ($normalCut): void {
                                        $other->whereNotIn('sport', self::COMBAT_SPORTS)
                                            ->where('starts_at', '>=', $normalCut);
                                    });
                            });
                    });
            })
            ->orderBy('starts_at');
    }

    public function scopeUpcoming(Builder $query, ?Carbon $at = null): Builder
    {
        return $query->published()
            ->where('starts_at', '>', ($at ?? now()))
            ->orderBy('starts_at');
    }

    /**
     * The window has closed: either the listed whistle has gone, or the match never
     * listed one and its sport-length assumed window has run out.
     */
    public function scopeFinished(Builder $query, ?Carbon $at = null): Builder
    {
        $at = $at ?? now();
        [$combatCut, $normalCut] = self::windowCuts($at);

        return $query->published()
            ->where(function (Builder $inner) use ($at, $combatCut, $normalCut): void {
                $inner->where('ends_at', '<', $at)
                    ->orWhere(function (Builder $open) use ($combatCut, $normalCut): void {
                        $open->whereNull('ends_at')
                            ->where(function (Builder $bySport) use ($combatCut, $normalCut): void {
                                $bySport->whereIn('sport', self::COMBAT_SPORTS)
                                    ->where('starts_at', '<', $combatCut)
                                    ->orWhere(function (Builder $other) use ($normalCut): void {
                                        $other->whereNotIn('sport', self::COMBAT_SPORTS)
                                            ->where('starts_at', '<', $normalCut);
                                    });
                            });
                    });
            })
            ->orderByDesc('starts_at');
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private static function windowCuts(Carbon $at): array
    {
        return [$at->copy()->subHours(4), $at->copy()->subHours(2)];
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * A draft fixture with a feed wired up is a rehearsal and must not leak the
     * broadcaster's address to the public schedule.
     */
    public function hasFeed(): bool
    {
        return filled($this->feed_url) && in_array($this->feed_kind, self::FEED_KINDS, true);
    }

    /**
     * Where a viewer sits relative to the broadcast, derived once here so no client
     * guesses from raw timestamps.
     *
     * A finished match is a result even before anybody has typed the score in — the
     * clock has gone, and a hub that calls that "nothing" is worse than one that says
     * the result is not confirmed yet.
     */
    public function state(?Carbon $at = null): string
    {
        $at ??= now();
        $end = $this->ends_at ?? $this->assumedEnd();

        if ($at->gt($end)) {
            return filled($this->replay_url) ? self::STATE_REPLAY : self::STATE_RESULT;
        }

        if (! $this->hasFeed()) {
            return $at->lt($this->starts_at) ? self::STATE_SCHEDULED : self::STATE_NONE;
        }

        return $at->lt($this->starts_at) ? self::STATE_SCHEDULED : self::STATE_LIVE;
    }

    public function isLiveNow(?Carbon $at = null): bool
    {
        return $this->state($at) === self::STATE_LIVE;
    }

    public function isGated(): bool
    {
        return $this->hasFeed() && $this->access !== self::ACCESS_FREE;
    }

    /**
     * The scoreboard line, worded for the sport: goals for football, a decision or a
     * stoppage for a fight.
     */
    public function scoreLine(): ?string
    {
        if ($this->score_a === null && $this->score_b === null) {
            return filled($this->result_note) ? $this->result_note : null;
        }

        $line = $this->contestant_a.' '.$this->score_a.' – '.$this->score_b.' '.$this->contestant_b;

        return filled($this->result_note) ? $line.' · '.$this->result_note : $line;
    }

    public function secondsToKickoff(?Carbon $at = null): int
    {
        $at ??= now();

        return max(0, (int) $at->diffInSeconds($this->starts_at, false));
    }

    /**
     * A match without a listed whistle is not broadcast for nine hours; the hub assumes
     * a sport-length window so the LIVE rail empties on its own.
     */
    public function assumedEnd(): ?Carbon
    {
        if ($this->ends_at !== null) {
            return $this->ends_at;
        }

        $hours = in_array($this->sport, self::COMBAT_SPORTS, true) ? 4 : 2;

        return (clone $this->starts_at)->addHours($hours);
    }

    public static function makeSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'match';

        return $base.'-'.Str::lower(Str::random(4));
    }
}
