<?php

namespace App\Modules\Jobs\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobCompany extends Model
{
    public const SIZE_UNKNOWN = 'unknown';

    public const SIZE_1_10 = '1-10';

    public const SIZE_11_50 = '11-50';

    public const SIZE_51_200 = '51-200';

    public const SIZE_201_500 = '201-500';

    public const SIZE_501_1000 = '501-1000';

    public const SIZE_1001_5000 = '1001-5000';

    public const SIZE_5000_PLUS = '5001+';

    public const SIZES = [
        self::SIZE_UNKNOWN,
        self::SIZE_1_10,
        self::SIZE_11_50,
        self::SIZE_51_200,
        self::SIZE_201_500,
        self::SIZE_501_1000,
        self::SIZE_1001_5000,
        self::SIZE_5000_PLUS,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'tagline',
        'description',
        'logo_path',
        'cover_path',
        'website_url',
        'industry',
        'company_size',
        'headquarters',
        'founded_year',
        'specialties',
        'business_id',
        'created_by',
        'verified_at',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'specialties' => 'array',
            'founded_year' => 'integer',
            'verified_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function postings(): HasMany
    {
        return $this->hasMany(JobPosting::class);
    }

    public function follows(): HasMany
    {
        return $this->hasMany(JobCompanyFollow::class);
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'job_company_follows')
            ->withPivot(['notify', 'created_at'])
            ->withTimestamps();
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(JobCandidateExperience::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function isFollowedBy(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $this->relationLoaded('follows')
            ? $this->follows->contains('user_id', $user->id)
            : $this->follows()->where('user_id', $user->id)->exists();
    }

    public function manages(User $user): bool
    {
        if ($this->created_by !== null && $this->created_by === $user->id) {
            return true;
        }

        return $this->business_id !== null && $this->business?->vendors
            ->contains('user_id', $user->id) === true;
    }
}
