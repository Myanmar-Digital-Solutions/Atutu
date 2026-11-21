<?php

namespace App\Modules\Awards\Models;

use App\Modules\Awards\Support\ApplicationFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class AwardCategory extends Model
{
    public const JUDGE_FAN = 'fan_vote';

    public const JUDGE_JURY = 'jury';

    public const JUDGE_MIXED = 'mixed';

    public const JUDGING_MODES = [
        self::JUDGE_FAN,
        self::JUDGE_JURY,
        self::JUDGE_MIXED,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_HIDDEN = 'hidden';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_HIDDEN,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'award_edition_id',
        'slug',
        'name',
        'name_myanmar',
        'description',
        'icon',
        'vertical',
        'application_fields',
        'allow_self_entry',
        'allow_public_nomination',
        'max_applications_per_member',
        'application_starts_at',
        'application_ends_at',
        'review_sla_days',
        'position',
        'max_nominees',
        'judging_mode',
        'jury_weight_bps',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'application_fields' => 'array',
            'position' => 'integer',
            'max_nominees' => 'integer',
            'max_applications_per_member' => 'integer',
            'jury_weight_bps' => 'integer',
            'allow_self_entry' => 'boolean',
            'allow_public_nomination' => 'boolean',
            'application_starts_at' => 'datetime',
            'application_ends_at' => 'datetime',
            'review_sla_days' => 'integer',
        ];
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(AwardEdition::class, 'award_edition_id');
    }

    public function nominees(): HasMany
    {
        return $this->hasMany(AwardNominee::class, 'award_category_id')->orderBy('position')->orderBy('id');
    }

    public function rounds(): HasMany
    {
        return $this->hasMany(AwardRound::class, 'award_category_id');
    }

    public function result(): HasMany
    {
        return $this->hasMany(AwardResult::class, 'award_category_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * Whether the crowd decides anything. A jury-only category still shows a ballot,
     * but it must not offer a vote button that leads nowhere.
     */
    public function acceptsFanVotes(): bool
    {
        return $this->judging_mode !== self::JUDGE_JURY;
    }

    /**
     * How much of the final score the jury carries, as a 0..1 fraction.
     */
    public function juryWeight(): float
    {
        return match ($this->judging_mode) {
            self::JUDGE_JURY => 1.0,
            self::JUDGE_MIXED => min(1.0, max(0.0, $this->jury_weight_bps / 10_000)),
            default => 0.0,
        };
    }

    public function openRound(?Carbon $at = null): ?AwardRound
    {
        $at ??= now();

        return $this->rounds()
            ->where('kind', AwardRound::KIND_VOTE)
            ->where('status', AwardRound::STATUS_OPEN)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $at))
            ->latest('id')
            ->first();
    }

    /**
     * Whether this category will take an entry of the given kind right now.
     *
     * A jury-only category still receives entries — the panel has to be given something to
     * judge — so this is deliberately not gated on `acceptsFanVotes()`.
     */
    public function acceptsEntryType(string $entryType): bool
    {
        return $entryType === AwardApplication::ENTRY_SELF
            ? $this->allow_self_entry
            : $this->allow_public_nomination;
    }

    /**
     * The category's own window narrows the edition's. Both have to agree, because a season
     * that closed cannot be reopened by one enthusiastic category, and a category that has
     * not opened yet must not collect entries just because the season is live.
     */
    public function applicationsOpen(?Carbon $at = null): bool
    {
        $at ??= now();

        if (! $this->isPublished()) {
            return false;
        }

        if ($this->application_starts_at !== null && $at->lt($this->application_starts_at)) {
            return false;
        }

        if ($this->application_ends_at !== null && $at->gte($this->application_ends_at)) {
            return false;
        }

        return $this->edition?->applicationsOpen($at) ?? false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fieldSchema(): array
    {
        $schema = array_values(array_filter(
            (array) $this->application_fields,
            static fn ($field): bool => is_array($field) && filled($field['key'] ?? null),
        ));

        return ApplicationFields::normalise($schema);
    }

    public function slaDays(): int
    {
        return max(1, (int) ($this->review_sla_days ?: $this->edition?->review_sla_days ?: 14));
    }
}
