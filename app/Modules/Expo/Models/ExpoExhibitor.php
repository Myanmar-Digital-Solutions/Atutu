<?php

namespace App\Modules\Expo\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpoExhibitor extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_WITHDRAWN = 'withdrawn';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'expo_event_id',
        'code',
        'name',
        'name_myanmar',
        'legal_name',
        'country',
        'country_code',
        'region',
        'sector',
        'sectors',
        'summary',
        'description',
        'products',
        'logo_url',
        'images',
        'contact_name',
        'contact_phone',
        'contact_messenger',
        'website',
        'facebook',
        'business_id',
        'is_featured',
        'is_verified',
        'views_count',
        'interests_count',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sectors' => 'array',
            'products' => 'array',
            'images' => 'array',
            'is_featured' => 'boolean',
            'is_verified' => 'boolean',
            'views_count' => 'integer',
            'interests_count' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(ExpoEvent::class, 'expo_event_id');
    }

    /** A pavilion or a large delegation may hold more than one booth. */
    public function booths(): HasMany
    {
        return $this->hasMany(ExpoBooth::class, 'expo_exhibitor_id')->orderBy('code');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function isForeign(): bool
    {
        return strtoupper((string) $this->country_code) !== 'MM';
    }
}
