<?php

namespace App\Modules\Jobs\Models;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A crew taking on work as one unit: either an application to a job posting
 * or a bid on a HireMe! request. The engagement snapshots the payout plan so
 * a later member change cannot rewrite money that was already agreed.
 */
class JobTeamEngagement extends Model
{
    public const KIND_JOB = 'job';

    public const KIND_HIRE = 'hire';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_APPLIED,
        self::STATUS_ACCEPTED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETED,
        self::STATUS_DECLINED,
        self::STATUS_WITHDRAWN,
        self::STATUS_CANCELLED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'job_posting_id',
        'hire_request_id',
        'hire_bid_id',
        'job_application_id',
        'lead_user_id',
        'applied_by',
        'kind',
        'status',
        'message',
        'proposed_amount',
        'agreed_amount',
        'currency',
        'payout_plan',
        'gross',
        'platform_fee',
        'net',
        'metadata',
        'applied_at',
        'accepted_at',
        'completed_at',
        'withdrawn_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proposed_amount' => 'integer',
            'agreed_amount' => 'integer',
            'payout_plan' => 'array',
            'gross' => 'integer',
            'platform_fee' => 'integer',
            'net' => 'integer',
            'metadata' => 'array',
            'applied_at' => 'datetime',
            'accepted_at' => 'datetime',
            'completed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $engagement): void {
            $engagement->uuid ??= (string) Str::ulid();
        });
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(JobTeam::class, 'team_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }

    public function hireRequest(): BelongsTo
    {
        return $this->belongsTo(HireServiceRequest::class, 'hire_request_id');
    }

    public function bid(): BelongsTo
    {
        return $this->belongsTo(HireBid::class, 'hire_bid_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_user_id');
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    public function earnings(): HasMany
    {
        return $this->hasMany(JobTeamEarning::class, 'engagement_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(JobTeamReview::class, 'engagement_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [
            self::STATUS_APPLIED,
            self::STATUS_ACCEPTED,
            self::STATUS_IN_PROGRESS,
        ], true);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }
}
