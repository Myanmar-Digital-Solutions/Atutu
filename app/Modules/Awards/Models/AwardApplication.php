<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One entry in one category of one ceremony, filed by one member.
 *
 * The row carries three different clocks that must not be confused with each other:
 * `status` is where a human reviewer got to, `processing_status` is whether the approved
 * decision has actually been carried out, and `result_status` is what the ballot decided
 * at the end. A member asking "what happened to my entry?" is answered by all three, which
 * is why they are separate columns rather than one long status string.
 *
 * `subject_lock` is the duplicate rule. A self-entry claims `c<category>:<subject>` for as
 * long as it is live, and the claim is released on withdrawal or rejection so the slot is not
 * burned. A nominee filing leaves it null: many members may second one artist, and a unique
 * column that treated those as duplicates would reject the second fan for agreeing with the
 * first. Withdrawn and rejected rows therefore read as unlocked, which is the point.
 */
class AwardApplication extends Model
{
    /**
     * Mirrors the column defaults so a freshly created entry reports its own state without
     * being read back. The API resource renders `processing_status` straight after `submit()`,
     * and a null there shows the member a blank where "not started" belongs.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'entry_type' => self::ENTRY_SELF,
        'status' => self::STATUS_SUBMITTED,
        'eligibility_status' => self::ELIGIBILITY_UNCHECKED,
        'processing_status' => self::PROCESSING_NOT_STARTED,
        'revision' => 1,
        'supports_count' => 0,
    ];

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_UNDER_REVIEW = 'under_review';

    /** The reviewer needs something the member holds; the ball is back in their court. */
    public const STATUS_CHANGES_REQUESTED = 'changes_requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_CHANGES_REQUESTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_WITHDRAWN,
    ];

    /** Still moving: counted in the queue, blocks a duplicate, may still be decided. */
    public const OPEN_STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_CHANGES_REQUESTED,
    ];

    /** A reviewer owes these a decision, so they are what an SLA clock runs on. */
    public const AWAITING_REVIEW_STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_UNDER_REVIEW,
    ];

    public const ENTRY_SELF = 'self';

    public const ENTRY_NOMINEE = 'nominee';

    public const ENTRY_TYPES = [
        self::ENTRY_SELF,
        self::ENTRY_NOMINEE,
    ];

    public const ELIGIBILITY_ELIGIBLE = 'eligible';

    public const ELIGIBILITY_INELIGIBLE = 'ineligible';

    public const ELIGIBILITY_UNCHECKED = 'unchecked';

    public const PROCESSING_NOT_STARTED = 'not_started';

    public const PROCESSING_COMPLETE = 'complete';

    public const PROCESSING_FAILED = 'failed';

    public const PROCESSING_STATUSES = [
        self::PROCESSING_NOT_STARTED,
        self::PROCESSING_COMPLETE,
        self::PROCESSING_FAILED,
    ];

    /**
     * What the ballot said, written only when an envelope is actually opened.
     *
     * A separate column from `status` because a sealed result is not a decision yet: an
     * entry whose category has been tallied but not revealed still reads as pending to its
     * owner, which is the truth the presenter has not told the room.
     */
    public const RESULT_SHORTLISTED = 'shortlisted';

    public const RESULT_WON = 'won';

    public const RESULT_NOT_SELECTED = 'not_selected';

    public const RESULT_STATUSES = [
        self::RESULT_SHORTLISTED,
        self::RESULT_WON,
        self::RESULT_NOT_SELECTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'award_edition_id',
        'award_category_id',
        'vertical',
        'entry_type',
        'applicant_user_id',
        'subject_user_id',
        'subject_vendor_id',
        'subject_signature',
        'subject_lock',
        'name',
        'name_myanmar',
        'work_title',
        'work_url',
        'representative_name',
        'city',
        'bio',
        'payload',
        'eligibility_snapshot',
        'eligibility_status',
        'status',
        'revision',
        'parent_id',
        'supports_count',
        'reviewed_by',
        'reviewed_at',
        'decision_code',
        'decision_note',
        'corrections_due_at',
        'processing_status',
        'processed_at',
        'processed_by',
        'award_nominee_id',
        'processing_note',
        'result_status',
        'result_at',
        'closed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'eligibility_snapshot' => 'array',
            'revision' => 'integer',
            'supports_count' => 'integer',
            'reviewed_at' => 'datetime',
            'corrections_due_at' => 'datetime',
            'processed_at' => 'datetime',
            'result_at' => 'datetime',
            'closed_at' => 'datetime',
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

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applicant_user_id');
    }

    /** Who the award would actually be given to, which is not always who filed it. */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(AwardApplicationDocument::class, 'award_application_id')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AwardApplicationEvent::class, 'award_application_id')->orderBy('id');
    }

    public function supports(): HasMany
    {
        return $this->hasMany(AwardApplicationSupport::class, 'award_application_id')->orderByDesc('id');
    }

    public function recognitions(): HasMany
    {
        return $this->hasMany(AwardRecognition::class, 'award_application_id')->orderBy('id');
    }

    public function nominee(): BelongsTo
    {
        return $this->belongsTo(AwardNominee::class, 'award_nominee_id');
    }

    public function winnerRecognition(): HasOne
    {
        return $this->hasOne(AwardRecognition::class, 'award_application_id')->where('kind', AwardRecognition::KIND_CERTIFICATE);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->whereIn('status', self::AWAITING_REVIEW_STATUSES);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVED);
    }

    /**
     * Approved but the decision has not been carried out yet — the work list for the
     * processor, and the queue an operator watches on the morning after the close.
     */
    public function scopeReadyToProcess(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVED)
            ->whereIn('processing_status', [self::PROCESSING_NOT_STARTED, self::PROCESSING_FAILED]);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function isAwaitingReview(): bool
    {
        return in_array($this->status, self::AWAITING_REVIEW_STATUSES, true);
    }

    /**
     * Whether this member may file again. A decided entry answers the question, so it does
     * not keep the slot warm; a withdrawn one frees the lock and lets somebody else in.
     */
    public function blocksResubmission(): bool
    {
        return $this->status !== self::STATUS_WITHDRAWN;
    }

    public function isSelfEntry(): bool
    {
        return $this->entry_type === self::ENTRY_SELF;
    }

    public function isDecided(): bool
    {
        return in_array($this->status, [self::STATUS_APPROVED, self::STATUS_REJECTED], true);
    }

    /**
     * The member said nothing is wrong with it any more; the reviewer's clock starts here
     * and again after every round of corrections, not at the original filing.
     */
    public function reviewClockStart(): ?Carbon
    {
        return $this->reviewed_at ?? $this->submittedAt();
    }

    public function submittedAt(): Carbon
    {
        return $this->created_at ?? now();
    }

    public function awaitingDays(): int
    {
        return (int) floor(
            max(0, now()->timestamp - $this->submittedAt()->timestamp) / 86_400,
        );
    }

    public function slaDays(): int
    {
        return max(1, (int) ($this->category?->review_sla_days
            ?? $this->edition?->review_sla_days
            ?? config('atutu.awards.review.sla_days', 14)));
    }

    public function isOverdue(): bool
    {
        return $this->isAwaitingReview() && $this->awaitingDays() > $this->slaDays();
    }

    /**
     * Corrections past their due date lapse rather than sitting in the member's court
     * forever, so a closed season cannot be reopened by somebody who stopped answering.
     */
    public function correctionsLapsed(?Carbon $at = null): bool
    {
        $at ??= now();

        return $this->status === self::STATUS_CHANGES_REQUESTED
            && $this->corrections_due_at !== null
            && $at->gt($this->corrections_due_at);
    }

    /**
     * The duplicate claim for a subject within one category.
     *
     * The category is part of the key because a member entitled to enter three categories
     * must not be stopped at the first one: the exclusive thing is "this subject's own filing
     * in this award", not "this subject, anywhere on the platform".
     */
    public static function lockFor(int $categoryId, string $signature): string
    {
        return 'c'.$categoryId.':'.$signature;
    }

    /**
     * A stable identity for the subject, used both for the duplicate lock and for matching
     * a crowd suggestion onto the entry it is really about.
     */
    public static function signatureFor(?int $userId, ?int $vendorId, ?string $name): string
    {
        if ($userId !== null) {
            return 'user:'.$userId;
        }

        if ($vendorId !== null) {
            return 'vendor:'.$vendorId;
        }

        return 'name:'.mb_strtolower(trim((string) $name));
    }
}
