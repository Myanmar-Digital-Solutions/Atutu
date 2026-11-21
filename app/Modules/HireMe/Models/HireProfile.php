<?php

namespace App\Modules\HireMe\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HireProfile extends Model
{
    public const PROVIDER_INDIVIDUAL = 'individual';

    public const PROVIDER_FREELANCE = 'freelance';

    public const PROVIDER_BUSINESS = 'business';

    public const PROVIDER_TYPES = [
        self::PROVIDER_INDIVIDUAL,
        self::PROVIDER_FREELANCE,
        self::PROVIDER_BUSINESS,
    ];

    public const PROFESSION_TEACHER = 'teacher';

    public const PROFESSION_ENGINEER = 'engineer';

    public const PROFESSION_ARTIST = 'artist';

    public const PROFESSION_DOCTOR = 'doctor';

    public const PROFESSION_LAWYER = 'lawyer';

    public const PROFESSION_NURSE = 'nurse';

    public const PROFESSION_ELECTRICIAN = 'electrician';

    public const PROFESSION_PLUMBER = 'plumber';

    public const PROFESSION_MECHANIC = 'mechanic';

    public const PROFESSION_DEVELOPER = 'developer';

    public const PROFESSION_DESIGNER = 'designer';

    public const PROFESSION_PHOTOGRAPHER = 'photographer';

    public const PROFESSION_CHEF = 'chef';

    public const PROFESSION_TRANSLATOR = 'translator';

    public const PROFESSION_ACCOUNTANT = 'accountant';

    public const PROFESSION_DRIVER = 'driver';

    public const PROFESSION_CLEANER = 'cleaner';

    public const PROFESSION_EARNER = 'earner';

    public const PROFESSION_OTHER = 'other';

    /**
     * Professions exposed in the HireMe! directory and request form.
     *
     * @var list<string>
     */
    public const PROFESSIONS = [
        self::PROFESSION_TEACHER,
        self::PROFESSION_ENGINEER,
        self::PROFESSION_ARTIST,
        self::PROFESSION_DOCTOR,
        self::PROFESSION_LAWYER,
        self::PROFESSION_NURSE,
        self::PROFESSION_ELECTRICIAN,
        self::PROFESSION_PLUMBER,
        self::PROFESSION_MECHANIC,
        self::PROFESSION_DEVELOPER,
        self::PROFESSION_DESIGNER,
        self::PROFESSION_PHOTOGRAPHER,
        self::PROFESSION_CHEF,
        self::PROFESSION_TRANSLATOR,
        self::PROFESSION_ACCOUNTANT,
        self::PROFESSION_DRIVER,
        self::PROFESSION_CLEANER,
        self::PROFESSION_EARNER,
        self::PROFESSION_OTHER,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SUSPENDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'provider_type',
        'profession',
        'headline',
        'bio',
        'business_name',
        'license_number',
        'credentials',
        'hourly_rate',
        'currency',
        'experience_years',
        'service_radius_km',
        'base_address',
        'latitude',
        'longitude',
        'is_online',
        'available_now',
        'status',
        'rejection_reason',
        'commission_bps',
        'jobs_blocked_at',
        'jobs_blocked_reason',
        'rating_avg',
        'ratings_count',
        'jobs_completed',
        'cancelled_jobs',
        'total_earnings',
        'location_updated_at',
        'last_online_at',
        'approved_at',
        'rejected_at',
        'suspended_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hourly_rate' => 'integer',
            'experience_years' => 'integer',
            'service_radius_km' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'is_online' => 'boolean',
            'available_now' => 'boolean',
            'commission_bps' => 'integer',
            'jobs_blocked_at' => 'datetime',
            'rating_avg' => 'float',
            'ratings_count' => 'integer',
            'jobs_completed' => 'integer',
            'cancelled_jobs' => 'integer',
            'total_earnings' => 'integer',
            'location_updated_at' => 'datetime',
            'last_online_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'suspended_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function professionDefinition(): BelongsTo
    {
        return $this->belongsTo(HireProfession::class, 'profession', 'code');
    }

    public function bids(): HasMany
    {
        return $this->hasMany(HireBid::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(HireServiceRequest::class, 'hire_profile_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(HireReview::class, 'professional_id', 'user_id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(HireOffer::class, 'hire_profile_id');
    }

    public function effectiveCommissionBps(): int
    {
        if ($this->commission_bps !== null) {
            return (int) $this->commission_bps;
        }

        $professionBps = $this->professionDefinition?->commission_bps;

        if ($professionBps !== null) {
            return (int) $professionBps;
        }

        return (int) config('atutu.hire_me.commission_bps', 1000);
    }

    public function professionRequiresLicense(): bool
    {
        return (bool) $this->professionDefinition?->requires_license;
    }

    public function isJobsBlocked(): bool
    {
        return $this->jobs_blocked_at !== null;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVED);
    }

    public function hasLocation(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
