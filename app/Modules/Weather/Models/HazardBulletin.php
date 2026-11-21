<?php

namespace App\Modules\Weather\Models;

use App\Modules\Weather\Support\HazardCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An alert published by an operator instead of a machine feed.
 *
 * Volcano, dam and industrial hazard bulletins have no free global upstream
 * that reaches Myanmar, so the department publishes them here and the merge
 * pipeline treats them like any other feed.
 */
class HazardBulletin extends Model
{
    public const MAX_RANGE_KM = 1000;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'hazard',
        'severity',
        'title',
        'title_myanmar',
        'body',
        'body_myanmar',
        'advice',
        'place',
        'lat',
        'lng',
        'radius_km',
        'source_name',
        'source_url',
        'published_at',
        'expires_at',
        'is_active',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'advice' => 'array',
            'lat' => 'float',
            'lng' => 'float',
            'radius_km' => 'integer',
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function isVolcanic(): bool
    {
        return in_array($this->hazard, ['volcano', 'ashfall'], true);
    }

    /**
     * Rows a member should be able to see right now.
     */
    public function scopeActiveNow(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('published_at', '<=', now())
            ->where(fn (Builder $inner) => $inner->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * Active rows inside a coarse box around the member, before the exact
     * radius is checked in PHP so the same query works on MySQL and sqlite.
     */
    public function scopeCovering(Builder $query, float $latitude, float $longitude, ?float $rangeKm = null): Builder
    {
        $range = min(self::MAX_RANGE_KM, max(1.0, $rangeKm ?? self::MAX_RANGE_KM));

        $query->activeNow();

        $deltaLat = $range / 111.0;
        $deltaLng = $range / max(20.0, 111.0 * cos(deg2rad($latitude)));

        return $query
            ->where(fn (Builder $inner) => $inner
                ->whereNull('lat')
                ->orWhere(fn (Builder $box) => $box
                    ->whereBetween('lat', [$latitude - $deltaLat, $latitude + $deltaLat])
                    ->whereBetween('lng', [$longitude - $deltaLng, $longitude + $deltaLng])));
    }

    /**
     * @return Builder<static>
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        $needle = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(function (Builder $inner) use ($needle): void {
            $inner->where('title', 'like', $needle)
                ->orWhere('title_myanmar', 'like', $needle)
                ->orWhere('body', 'like', $needle)
                ->orWhere('place', 'like', $needle)
                ->orWhere('source_name', 'like', $needle);
        });
    }

    public function hazardLabel(): string
    {
        return HazardCatalog::label($this->hazard);
    }
}
