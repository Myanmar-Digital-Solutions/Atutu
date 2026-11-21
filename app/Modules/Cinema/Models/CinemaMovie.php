<?php

namespace App\Modules\Cinema\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CinemaMovie extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_ARCHIVED,
    ];

    public const AGE_RATINGS = ['G', 'PG', 'PG-13', '16+', '18+'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'title',
        'synopsis',
        'genres',
        'duration_minutes',
        'age_rating',
        'language',
        'release_date',
        'poster_url',
        'backdrop_url',
        'trailer_url',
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
            'genres' => 'array',
            'duration_minutes' => 'integer',
            'release_date' => 'date',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function showtimes(): HasMany
    {
        return $this->hasMany(CinemaShowtime::class);
    }

    public function watchlistEntries(): HasMany
    {
        return $this->hasMany(CinemaWatchlistEntry::class);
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
