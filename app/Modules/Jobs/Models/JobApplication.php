<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Learning\Models\CourseCertificate;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class JobApplication extends Model
{
    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_REVIEWING = 'reviewing';

    public const STATUS_SHORTLISTED = 'shortlisted';

    public const STATUS_INTERVIEWED = 'interviewed';

    public const STATUS_OFFER = 'offer';

    public const STATUS_HIRED = 'hired';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_REVIEWING,
        self::STATUS_SHORTLISTED,
        self::STATUS_INTERVIEWED,
        self::STATUS_OFFER,
        self::STATUS_HIRED,
        self::STATUS_REJECTED,
        self::STATUS_WITHDRAWN,
    ];

    /**
     * The LinkedIn pipeline columns an employer drags candidates through.
     *
     * @var list<string>
     */
    public const PIPELINE_STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_REVIEWING,
        self::STATUS_SHORTLISTED,
        self::STATUS_INTERVIEWED,
        self::STATUS_OFFER,
        self::STATUS_HIRED,
    ];

    /**
     * Stages a candidate may still withdraw from.
     *
     * @var list<string>
     */
    public const WITHDRAWABLE_STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_REVIEWING,
        self::STATUS_SHORTLISTED,
        self::STATUS_INTERVIEWED,
    ];

    public const VIA_MANUAL = 'manual';

    public const VIA_PROFILE = 'profile';

    public const VIA_EXTERNAL = 'external';

    public const VIA_TEAM = 'team';

    public const VIA_TYPES = [
        self::VIA_MANUAL,
        self::VIA_PROFILE,
        self::VIA_EXTERNAL,
        self::VIA_TEAM,
    ];

    public const INTERVIEW_MODES = ['onsite', 'phone', 'video'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'job_posting_id',
        'user_id',
        'team_id',
        'job_share_id',
        'cover_letter',
        'employer_notes',
        'interview_at',
        'interview_mode',
        'interview_location',
        'interview_notes',
        'status',
        'status_changed_at',
        'withdrawn_at',
        'employer_viewed_at',
        'applied_via',
        'resume_path',
        'resume_name',
        'profile_snapshot',
        'tags',
        'rating',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'interview_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'employer_viewed_at' => 'datetime',
            'profile_snapshot' => 'array',
            'tags' => 'array',
            'rating' => 'integer',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(JobShare::class, 'job_share_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(JobTeam::class, 'team_id');
    }

    public function isTeamApplication(): bool
    {
        return $this->team_id !== null;
    }

    public function teamEngagement(): HasOne
    {
        return $this->hasOne(JobTeamEngagement::class, 'job_application_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(JobApplicationEvent::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(JobApplicationAnswer::class, 'job_application_id')->orderBy('id');
    }

    public function hasResume(): bool
    {
        return $this->resume_path !== null && trim((string) $this->resume_path) !== '';
    }

    /**
     * The candidate details sent with the application. Older rows have no
     * snapshot, so callers fall back to the live profile.
     */
    public function snapshot(): array
    {
        return is_array($this->profile_snapshot) ? $this->profile_snapshot : [];
    }

    public function certificates(): BelongsToMany
    {
        return $this->belongsToMany(CourseCertificate::class, 'job_application_certificates')
            ->withTimestamps();
    }

    public function isWithdrawable(): bool
    {
        return in_array($this->status, self::WITHDRAWABLE_STATUSES, true);
    }
}
