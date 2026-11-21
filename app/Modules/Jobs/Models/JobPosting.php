<?php

namespace App\Modules\Jobs\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobPosting extends Model
{
    public const TYPE_FULL_TIME = 'full_time';

    public const TYPE_PART_TIME = 'part_time';

    public const TYPE_CONTRACT = 'contract';

    public const TYPE_INTERNSHIP = 'internship';

    public const TYPE_TEMPORARY = 'temporary';

    public const EMPLOYMENT_TYPES = [
        self::TYPE_FULL_TIME,
        self::TYPE_PART_TIME,
        self::TYPE_CONTRACT,
        self::TYPE_INTERNSHIP,
        self::TYPE_TEMPORARY,
    ];

    public const WORKPLACE_REMOTE = 'remote';

    public const WORKPLACE_HYBRID = 'hybrid';

    public const WORKPLACE_ONSITE = 'onsite';

    public const WORKPLACE_TYPES = [
        self::WORKPLACE_REMOTE,
        self::WORKPLACE_HYBRID,
        self::WORKPLACE_ONSITE,
    ];

    public const SENIORITY_INTERNSHIP = 'internship';

    public const SENIORITY_ENTRY = 'entry';

    public const SENIORITY_ASSOCIATE = 'associate';

    public const SENIORITY_MID_SENIOR = 'mid_senior';

    public const SENIORITY_DIRECTOR = 'director';

    public const SENIORITY_EXECUTIVE = 'executive';

    public const SENIORITY_LEVELS = [
        self::SENIORITY_INTERNSHIP,
        self::SENIORITY_ENTRY,
        self::SENIORITY_ASSOCIATE,
        self::SENIORITY_MID_SENIOR,
        self::SENIORITY_DIRECTOR,
        self::SENIORITY_EXECUTIVE,
    ];

    public const POSTED_WINDOWS = [1, 7, 14, 30];

    public const CATEGORY_TECHNOLOGY = 'technology';

    public const CATEGORY_SALES = 'sales';

    public const CATEGORY_MARKETING = 'marketing';

    public const CATEGORY_FINANCE = 'finance';

    public const CATEGORY_HEALTHCARE = 'healthcare';

    public const CATEGORY_EDUCATION = 'education';

    public const CATEGORY_HOSPITALITY = 'hospitality';

    public const CATEGORY_LOGISTICS = 'logistics';

    public const CATEGORY_CONSTRUCTION = 'construction';

    public const CATEGORY_OTHER = 'other';

    public const CATEGORIES = [
        self::CATEGORY_TECHNOLOGY,
        self::CATEGORY_SALES,
        self::CATEGORY_MARKETING,
        self::CATEGORY_FINANCE,
        self::CATEGORY_HEALTHCARE,
        self::CATEGORY_EDUCATION,
        self::CATEGORY_HOSPITALITY,
        self::CATEGORY_LOGISTICS,
        self::CATEGORY_CONSTRUCTION,
        self::CATEGORY_OTHER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'business_id',
        'payment_id',
        'fee_paid',
        'title',
        'slug',
        'company',
        'job_company_id',
        'category',
        'location',
        'employment_type',
        'workplace_type',
        'seniority_level',
        'easy_apply',
        'resume_required',
        'description',
        'requirements',
        'skills',
        'salary_min',
        'salary_max',
        'currency',
        'is_remote',
        'contact_email',
        'contact_phone',
        'apply_url',
        'expires_at',
        'is_featured',
        'featured_until',
        'renewed_at',
        'expiry_reminder_sent_at',
        'views_count',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'skills' => 'array',
            'salary_min' => 'integer',
            'salary_max' => 'integer',
            'fee_paid' => 'integer',
            'is_remote' => 'boolean',
            'easy_apply' => 'boolean',
            'resume_required' => 'boolean',
            'expires_at' => 'datetime',
            'is_featured' => 'boolean',
            'featured_until' => 'datetime',
            'renewed_at' => 'datetime',
            'expiry_reminder_sent_at' => 'datetime',
            'views_count' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class);
    }

    public function savedBy(): HasMany
    {
        return $this->hasMany(SavedJob::class);
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function companyProfile(): BelongsTo
    {
        return $this->belongsTo(JobCompany::class, 'job_company_id');
    }

    public function screeningQuestions(): HasMany
    {
        return $this->hasMany(JobScreeningQuestion::class)->orderBy('position')->orderBy('id');
    }

    public function recentViews(): HasMany
    {
        return $this->hasMany(JobRecentView::class, 'job_posting_id');
    }

    /**
     * LinkedIn-style "workplace type". Legacy rows only carried the remote
     * switch, so a missing value still resolves to remote when flagged.
     */
    public function workplace(): string
    {
        $type = (string) ($this->workplace_type ?: self::WORKPLACE_ONSITE);

        if ($type === self::WORKPLACE_ONSITE && $this->is_remote) {
            return self::WORKPLACE_REMOTE;
        }

        return $type;
    }

    public function acceptsProfileApplications(): bool
    {
        return $this->easy_apply && $this->apply_url === null;
    }

    public function employerType(): string
    {
        return $this->business_id !== null ? 'business' : 'user';
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id !== null && $this->user_id === $user->id;
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()));
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->where('is_featured', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('featured_until')
                ->orWhere('featured_until', '>=', now()));
    }

    public function isOpen(): bool
    {
        return (bool) $this->is_active
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function isFeaturedNow(): bool
    {
        return (bool) $this->is_featured
            && ($this->featured_until === null || $this->featured_until->isFuture());
    }
}
