<?php

namespace App\Modules\Tours\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tour extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_SUSPENDED,
        self::STATUS_ARCHIVED,
    ];

    public const CATEGORY_DAY_TRIP = 'day_trip';

    public const CATEGORY_TREKKING = 'trekking';

    public const CATEGORY_CULTURAL = 'cultural';

    public const CATEGORY_FOOD = 'food';

    public const CATEGORY_ADVENTURE = 'adventure';

    public const CATEGORY_WELLNESS = 'wellness';

    public const CATEGORIES = [
        self::CATEGORY_DAY_TRIP,
        self::CATEGORY_TREKKING,
        self::CATEGORY_CULTURAL,
        self::CATEGORY_FOOD,
        self::CATEGORY_ADVENTURE,
        self::CATEGORY_WELLNESS,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'title',
        'summary',
        'description',
        'category',
        'city',
        'meeting_point',
        'duration_minutes',
        'includes',
        'excludes',
        'images',
        'cover_image_url',
        'base_price',
        'currency',
        'min_participants',
        'max_participants',
        'operator_name',
        'provider_user_id',
        'status',
        'is_featured',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'includes' => 'array',
            'excludes' => 'array',
            'images' => 'array',
            'base_price' => 'integer',
            'min_participants' => 'integer',
            'max_participants' => 'integer',
            'provider_user_id' => 'integer',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function departures(): HasMany
    {
        return $this->hasMany(TourDeparture::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(TourBooking::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_user_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }
}
