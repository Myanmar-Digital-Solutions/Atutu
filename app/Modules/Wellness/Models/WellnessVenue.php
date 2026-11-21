<?php

namespace App\Modules\Wellness\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WellnessVenue extends Model
{
    public const TYPE_GYM = 'gym';

    public const TYPE_SPA = 'spa';

    public const TYPE_YOGA = 'yoga';

    public const TYPE_MASSAGE = 'massage';

    public const TYPE_CLINIC = 'clinic';

    public const TYPES = [
        self::TYPE_GYM,
        self::TYPE_SPA,
        self::TYPE_YOGA,
        self::TYPE_MASSAGE,
        self::TYPE_CLINIC,
    ];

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

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'type',
        'description',
        'address',
        'city',
        'area',
        'phone',
        'latitude',
        'longitude',
        'images',
        'cover_image_url',
        'open_time',
        'close_time',
        'currency',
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
            'latitude' => 'float',
            'longitude' => 'float',
            'images' => 'array',
            'provider_user_id' => 'integer',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function services(): HasMany
    {
        return $this->hasMany(WellnessService::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(WellnessAppointment::class);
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
