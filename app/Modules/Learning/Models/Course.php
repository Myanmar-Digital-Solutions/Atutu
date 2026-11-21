<?php

namespace App\Modules\Learning\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Course extends Model
{
    use SoftDeletes;

    public const LEVEL_BEGINNER = 'beginner';

    public const LEVEL_INTERMEDIATE = 'intermediate';

    public const LEVEL_ADVANCED = 'advanced';

    public const LEVEL_ALL = 'all_levels';

    public const LEVELS = [
        self::LEVEL_BEGINNER,
        self::LEVEL_INTERMEDIATE,
        self::LEVEL_ADVANCED,
        self::LEVEL_ALL,
    ];

    public const CATEGORY_DEVELOPMENT = 'development';

    public const CATEGORY_DESIGN = 'design';

    public const CATEGORY_BUSINESS = 'business';

    public const CATEGORY_MARKETING = 'marketing';

    public const CATEGORY_IT_SOFTWARE = 'it_software';

    public const CATEGORY_PERSONAL_DEVELOPMENT = 'personal_development';

    public const CATEGORY_PHOTOGRAPHY = 'photography';

    public const CATEGORY_MUSIC = 'music';

    public const CATEGORY_HEALTH = 'health';

    public const CATEGORY_LANGUAGE = 'language';

    public const CATEGORY_ACADEMICS = 'academics';

    public const CATEGORY_OTHER = 'other';

    public const CATEGORIES = [
        self::CATEGORY_DEVELOPMENT,
        self::CATEGORY_DESIGN,
        self::CATEGORY_BUSINESS,
        self::CATEGORY_MARKETING,
        self::CATEGORY_IT_SOFTWARE,
        self::CATEGORY_PERSONAL_DEVELOPMENT,
        self::CATEGORY_PHOTOGRAPHY,
        self::CATEGORY_MUSIC,
        self::CATEGORY_HEALTH,
        self::CATEGORY_LANGUAGE,
        self::CATEGORY_ACADEMICS,
        self::CATEGORY_OTHER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'business_id',
        'title',
        'slug',
        'subtitle',
        'description',
        'category',
        'level',
        'language',
        'thumbnail_url',
        'promo_video_url',
        'price',
        'currency',
        'outcomes',
        'requirements',
        'audience',
        'lessons_count',
        'total_duration_seconds',
        'students_count',
        'rating_avg',
        'reviews_count',
        'is_published',
        'is_featured',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'outcomes' => 'array',
            'requirements' => 'array',
            'audience' => 'array',
            'lessons_count' => 'integer',
            'total_duration_seconds' => 'integer',
            'students_count' => 'integer',
            'rating_avg' => 'float',
            'reviews_count' => 'integer',
            'is_published' => 'boolean',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(CourseSection::class)->orderBy('position')->orderBy('id');
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(CourseLesson::class);
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(CourseEnrollment::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CourseReview::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(CourseCertificate::class);
    }

    public function isFree(): bool
    {
        return $this->price <= 0;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id !== null && $this->user_id === $user->id;
    }

    public function isVisibleTo(User $user): bool
    {
        return $this->is_published || $this->isOwnedBy($user) || $user->isAdmin();
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }
}
