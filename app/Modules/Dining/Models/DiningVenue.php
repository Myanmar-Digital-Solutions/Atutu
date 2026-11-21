<?php

namespace App\Modules\Dining\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiningVenue extends Model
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

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'cuisine',
        'description',
        'address',
        'city',
        'area',
        'latitude',
        'longitude',
        'phone',
        'price_level',
        'opening_hours',
        'amenities',
        'images',
        'cover_image_url',
        'rating_avg',
        'reviews_count',
        'deposit_amount',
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
            'price_level' => 'integer',
            'opening_hours' => 'array',
            'amenities' => 'array',
            'images' => 'array',
            'rating_avg' => 'float',
            'reviews_count' => 'integer',
            'deposit_amount' => 'integer',
            'provider_user_id' => 'integer',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function tables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(DiningReservation::class);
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

    /**
     * @return array{open: string, close: string}
     */
    public function serviceWindow(): array
    {
        return [
            'open' => (string) config('atutu.dining.open_time', '10:00'),
            'close' => (string) config('atutu.dining.close_time', '22:00'),
        ];
    }
}
