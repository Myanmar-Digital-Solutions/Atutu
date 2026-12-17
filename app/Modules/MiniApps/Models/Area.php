<?php

namespace App\Modules\MiniApps\Models;

use App\Modules\Territory\Models\GeoDivision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Area extends Model
{
    /**
     * The member directory reads every area in one cached payload. It is keyed here so
     * the models that change what that payload says can drop it themselves, rather
     * than relying on each admin screen to remember.
     */
    public const CACHE_KEY = 'atutu.miniapps.areas.v2';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'city',
        'geo_division_id',
        'latitude',
        'longitude',
        'image_url',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function businesses(): HasMany
    {
        return $this->hasMany(Business::class);
    }

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    /**
     * The administrative township this area was built from, when the geography
     * import matched the slugs. Territory coverage is read through this link; a
     * demo or hand-written area may legitimately have none.
     */
    public function geoDivision(): BelongsTo
    {
        return $this->belongsTo(GeoDivision::class, 'geo_division_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
