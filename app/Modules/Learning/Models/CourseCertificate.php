<?php

namespace App\Modules\Learning\Models;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class CourseCertificate extends Model
{
    public const ISSUER_USER = 'user';

    public const ISSUER_BUSINESS = 'business';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_REVOKED = 'revoked';

    /**
     * Course categories that make a certificate meaningful for a job category.
     *
     * @var array<string, list<string>>
     */
    private const RELEVANT_CATEGORIES = [
        JobPosting::CATEGORY_TECHNOLOGY => [
            Course::CATEGORY_DEVELOPMENT,
            Course::CATEGORY_IT_SOFTWARE,
            Course::CATEGORY_DESIGN,
        ],
        JobPosting::CATEGORY_MARKETING => [
            Course::CATEGORY_MARKETING,
            Course::CATEGORY_BUSINESS,
            Course::CATEGORY_DESIGN,
        ],
        JobPosting::CATEGORY_SALES => [
            Course::CATEGORY_BUSINESS,
            Course::CATEGORY_MARKETING,
        ],
        JobPosting::CATEGORY_FINANCE => [
            Course::CATEGORY_BUSINESS,
            Course::CATEGORY_IT_SOFTWARE,
        ],
        JobPosting::CATEGORY_EDUCATION => [
            Course::CATEGORY_ACADEMICS,
            Course::CATEGORY_LANGUAGE,
            Course::CATEGORY_PERSONAL_DEVELOPMENT,
        ],
        JobPosting::CATEGORY_HEALTHCARE => [
            Course::CATEGORY_HEALTH,
        ],
        JobPosting::CATEGORY_HOSPITALITY => [
            Course::CATEGORY_BUSINESS,
            Course::CATEGORY_LANGUAGE,
            Course::CATEGORY_HEALTH,
        ],
        JobPosting::CATEGORY_LOGISTICS => [
            Course::CATEGORY_BUSINESS,
            Course::CATEGORY_IT_SOFTWARE,
        ],
        JobPosting::CATEGORY_CONSTRUCTION => [
            Course::CATEGORY_IT_SOFTWARE,
            Course::CATEGORY_BUSINESS,
        ],
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'course_enrollment_id',
        'course_id',
        'user_id',
        'issuer_user_id',
        'business_id',
        'certificate_number',
        'verification_code',
        'recipient_name',
        'course_title',
        'issuer_name',
        'issuer_type',
        'category',
        'issued_at',
        'expires_at',
        'revoked_at',
        'revoked_by',
        'revocation_reason',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(CourseEnrollment::class, 'course_enrollment_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issuer_user_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function applications(): BelongsToMany
    {
        return $this->belongsToMany(JobApplication::class, 'job_application_certificates')
            ->withTimestamps();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isValid(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    public function status(): string
    {
        if ($this->isRevoked()) {
            return self::STATUS_REVOKED;
        }

        return $this->isExpired() ? 'expired' : self::STATUS_ISSUED;
    }

    public function scopeValid(Builder $query): Builder
    {
        return $query
            ->whereNull('revoked_at')
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()));
    }

    /**
     * A certificate is relevant when its course category maps to the job
     * category or when the course title matches one of the required skills.
     */
    public function isRelevantTo(JobPosting $job): bool
    {
        $courseCategory = (string) ($this->category ?? $this->course?->category ?? '');

        if ($courseCategory !== '' && in_array(
            $courseCategory,
            self::RELEVANT_CATEGORIES[$job->category] ?? [],
            true,
        )) {
            return true;
        }

        $haystack = mb_strtolower($this->course_title.' '.$courseCategory);

        foreach ($job->skills ?? [] as $skill) {
            $skill = mb_strtolower(trim((string) $skill));

            if ($skill !== '' && mb_strlen($skill) >= 3 && str_contains($haystack, $skill)) {
                return true;
            }
        }

        return false;
    }

    public function canBeManagedBy(User $user): bool
    {
        if ($user->isAdmin() || $this->issuer_user_id === $user->id) {
            return true;
        }

        if ($this->business === null) {
            return false;
        }

        return $this->business->vendors()->where('user_id', $user->id)->exists();
    }
}
