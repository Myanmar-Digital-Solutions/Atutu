<?php

namespace App\Modules\Awards\Models;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class AwardEdition extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_NOMINATING = 'nominating';

    public const STATUS_VOTING = 'voting';

    public const STATUS_JUDGING = 'judging';

    public const STATUS_SEALED = 'sealed';

    public const STATUS_REVEALED = 'revealed';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_NOMINATING,
        self::STATUS_VOTING,
        self::STATUS_JUDGING,
        self::STATUS_SEALED,
        self::STATUS_REVEALED,
        self::STATUS_ARCHIVED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'title',
        'title_myanmar',
        'description',
        'year',
        'edition_of',
        'cover_image_url',
        'booking_event_id',
        'host_name',
        'broadcaster_name',
        'city',
        'timezone',
        'status',
        'nomination_starts_at',
        'nomination_ends_at',
        'voting_starts_at',
        'voting_ends_at',
        'reveal_at',
        'rules',
        'allow_member_nominations',
        'max_nominations_per_member',
        'allow_applications',
        'application_opens_at',
        'application_closes_at',
        'review_sla_days',
        'boost_revenue',
        'settled_at',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'nomination_starts_at' => 'datetime',
            'nomination_ends_at' => 'datetime',
            'voting_starts_at' => 'datetime',
            'voting_ends_at' => 'datetime',
            'reveal_at' => 'datetime',
            'application_opens_at' => 'datetime',
            'application_closes_at' => 'datetime',
            'allow_member_nominations' => 'boolean',
            'allow_applications' => 'boolean',
            'max_nominations_per_member' => 'integer',
            'review_sla_days' => 'integer',
            'boost_revenue' => 'integer',
            'settled_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'booking_event_id');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(AwardCategory::class, 'award_edition_id')->orderBy('position')->orderBy('id');
    }

    public function rounds(): HasMany
    {
        return $this->hasMany(AwardRound::class, 'award_edition_id');
    }

    public function nominees(): HasManyThrough
    {
        return $this->hasManyThrough(AwardNominee::class, AwardCategory::class, 'award_edition_id', 'award_category_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(AwardResult::class, 'award_edition_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * A shared link names the ceremony by slug, a notification only carries its id, so
     * route binding accepts either and the client never has to translate between them.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $column = ctype_digit((string) $value) ? 'id' : 'slug';

        return $this->newQuery()->where($column, $value)->firstOrFail();
    }

    public function scopePubliclyListed(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_NOMINATING,
            self::STATUS_VOTING,
            self::STATUS_JUDGING,
            self::STATUS_SEALED,
            self::STATUS_REVEALED,
        ]);
    }

    public function scopeOpenForVoting(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_VOTING)
            ->where(fn (Builder $inner) => $inner
                ->whereNull('voting_starts_at')->orWhere('voting_starts_at', '<=', now()))
            ->where(fn (Builder $inner) => $inner
                ->whereNull('voting_ends_at')->orWhere('voting_ends_at', '>', now()));
    }

    public function isOpen(): bool
    {
        return $this->status !== self::STATUS_DRAFT && $this->status !== self::STATUS_ARCHIVED;
    }

    public function nominationsOpen(?Carbon $at = null): bool
    {
        $at ??= now();

        if (! $this->allow_member_nominations || $this->status !== self::STATUS_NOMINATING) {
            return false;
        }

        if ($this->nomination_starts_at !== null && $at->lt($this->nomination_starts_at)) {
            return false;
        }

        return $this->nomination_ends_at === null || $at->lt($this->nomination_ends_at);
    }

    /**
     * Whether the doors are open for members to file an entry at all.
     *
     * Deliberately keyed on its own switch rather than on the ceremony being in its
     * nomination phase: an operator who collects entries and a fan who suggests an artist
     * are different jobs on different clocks, and folding them into one flag is how a
     * season ends up silently not accepting entries because somebody advanced the phase.
     */
    public function applicationsOpen(?Carbon $at = null): bool
    {
        $at ??= now();

        if (! $this->allow_applications || ! $this->isOpen()) {
            return false;
        }

        if ($this->application_opens_at !== null && $at->lt($this->application_opens_at)) {
            return false;
        }

        return $this->application_closes_at === null || $at->lt($this->application_closes_at);
    }

    /**
     * @return array{open: bool, starts_at: string|null, ends_at: string|null}
     */
    public function applicationWindow(?Carbon $at = null): array
    {
        $at ??= now();

        return [
            'open' => $this->applicationsOpen($at),
            'starts_at' => $this->application_opens_at?->toIso8601String(),
            'ends_at' => $this->application_closes_at?->toIso8601String(),
        ];
    }

    public function votingOpen(?Carbon $at = null): bool
    {
        $at ??= now();

        if ($this->status !== self::STATUS_VOTING && $this->status !== self::STATUS_JUDGING) {
            return false;
        }

        if ($this->voting_starts_at !== null && $at->lt($this->voting_starts_at)) {
            return false;
        }

        return $this->voting_ends_at === null || $at->lt($this->voting_ends_at);
    }

    /**
     * The edition only tells the truth about winners once the envelope is open.
     *
     * Filing a ceremony away is the step after the reveal, never a way to unannounced it:
     * the console refuses to take a published night back to an earlier phase and only lets
     * it move to the archive. So an archived night keeps publishing what the stage said,
     * which is what the hall of fame links to.
     */
    public function isRevealed(?Carbon $at = null): bool
    {
        $at ??= now();

        return $this->status === self::STATUS_REVEALED
            || $this->status === self::STATUS_ARCHIVED
            || ($this->reveal_at !== null && $at->gte($this->reveal_at));
    }
}
