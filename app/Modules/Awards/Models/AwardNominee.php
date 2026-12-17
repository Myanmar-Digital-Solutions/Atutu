<?php

namespace App\Modules\Awards\Models;

use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AwardNominee extends Model
{
    public const STATUS_SHORTLISTED = 'shortlisted';

    /** Proposed and still waiting on a reviewer — on the record, off the ballot. */
    public const STATUS_NOMINATED = 'nominated';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_WINNER = 'winner';

    public const STATUSES = [
        self::STATUS_NOMINATED,
        self::STATUS_SHORTLISTED,
        self::STATUS_WITHDRAWN,
        self::STATUS_WINNER,
    ];

    /** Written in by an operator in the console. */
    public const SOURCE_ADMIN = 'admin';

    /** Carried over from an approved member application. */
    public const SOURCE_APPLICATION = 'application';

    /** Suggested by the crowd and promoted without a filed entry behind it. */
    public const SOURCE_NOMINATION = 'nomination';

    public const SOURCES = [
        self::SOURCE_ADMIN,
        self::SOURCE_APPLICATION,
        self::SOURCE_NOMINATION,
    ];

    /**
     * Fail closed. The column used to default to `shortlisted`, so a row created without a
     * deliberate status landed straight on a public ballot — the exact outcome a review step
     * exists to prevent. `nominated` means "on the record, off the ballot".
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_NOMINATED,
        'source' => self::SOURCE_ADMIN,
        'votes_count' => 0,
        'nominations_count' => 0,
        'supports_count' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'award_category_id',
        'award_application_id',
        'vendor_id',
        'user_id',
        'subject_user_id',
        'source',
        'name',
        'name_myanmar',
        'work_title',
        'work_url',
        'representative_name',
        'bio',
        'cover_image_url',
        'position',
        'status',
        'votes_count',
        'nominations_count',
        'supports_count',
        'jury_score',
        'reviewed_by',
        'reviewed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'votes_count' => 'integer',
            'nominations_count' => 'integer',
            'supports_count' => 'integer',
            'jury_score' => 'decimal:2',
            'reviewed_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AwardCategory::class, 'award_category_id');
    }

    /**
     * The application this ballot line was approved from, when there was one. Kept so a
     * reviewer can always get back to the evidence a decision was made on.
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(AwardApplication::class, 'award_application_id');
    }

    /**
     * The artist this nominee is. Left null only for a nominee the public nominated
     * that has no Atutu profile yet, which is a lead for the organisers, not a voter.
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * The member who filed or seconded this onto the list. Not the award's recipient —
     * reading a win onto this column congratulates the fan instead of the artist, which is
     * exactly the bug `subject_user_id` exists to separate.
     */
    public function supporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The members who seconded this name. A unique index on (nominee, member) in this
     * relation is what stopped one fan from adding unlimited support to one artist.
     *
     * @return HasMany<AwardApplicationSupport>
     */
    public function supports(): HasMany
    {
        return $this->hasMany(AwardApplicationSupport::class, 'award_nominee_id');
    }

    /** Who the award is actually about, when they hold an Atutu account. */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(AwardVote::class, 'award_nominee_id');
    }

    public function juryScores(): HasMany
    {
        return $this->hasMany(AwardJuryScore::class, 'award_nominee_id');
    }

    public function scopeShortlisted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SHORTLISTED);
    }

    public function isVotable(): bool
    {
        return $this->status === self::STATUS_SHORTLISTED;
    }
}
