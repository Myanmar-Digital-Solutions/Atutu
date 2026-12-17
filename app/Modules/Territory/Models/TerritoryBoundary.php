<?php

declare(strict_types=1);

namespace App\Modules\Territory\Models;

use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use App\Modules\Territory\Support\GeoRing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The shape of one rung of the ladder.
 *
 * A `GeoDivision` carries a centroid, which can only ever answer "which township is
 * this nearest to". This answers "is this point inside the township", which is the
 * difference between a representative's ground being a promise and being a guess.
 *
 * The ring is stored in GeoJSON order, `[lng, lat]`, so the same array a map editor
 * draws is the array the containment test reads and the array a client can plot
 * without a conversion step in between.
 *
 * The bounding box and the vertex count are written by the model, never accepted from
 * a caller. They are the SQL prefilter that keeps "which of 359 townships contains
 * this GPS fix" one indexed query instead of three hundred and fifty-nine JSON reads,
 * and a box that disagrees with its own ring would quietly hide a township forever.
 */
class TerritoryBoundary extends Model
{
    use KeepsPlatformConnection;

    public const SOURCE_OSM = 'osm';

    public const SOURCE_DRAWN = 'drawn';

    /**
     * @var list<string>
     */
    public const SOURCES = [self::SOURCE_OSM, self::SOURCE_DRAWN];

    /**
     * @var array<string, string>
     */
    public const SOURCE_LABELS = [
        self::SOURCE_OSM => 'OpenStreetMap outline',
        self::SOURCE_DRAWN => 'Traced by an operator',
    ];

    protected $table = 'territory_boundaries';

    protected $fillable = [
        'territory_id',
        'source',
        'osm_relation_id',
        'ring',
        'vertex_count',
        'min_lat',
        'max_lat',
        'min_lng',
        'max_lng',
        'area_km2',
        'revised_by',
        'revised_at',
        'is_active',
    ];

    protected $casts = [
        'ring' => 'array',
        'vertex_count' => 'integer',
        'min_lat' => 'float',
        'max_lat' => 'float',
        'min_lng' => 'float',
        'max_lng' => 'float',
        'area_km2' => 'float',
        'is_active' => 'boolean',
        'revised_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $boundary): void {
            $ring = GeoRing::normalise($boundary->ring ?? []);
            $bounds = GeoRing::bounds($ring);

            $boundary->forceFill([
                'ring' => $ring,
                'vertex_count' => count($ring),
                'ring_hash' => GeoRing::hash($ring),
                'area_km2' => GeoRing::areaKm2($ring),
            ] + $bounds);
        });
    }

    public function territory(): BelongsTo
    {
        return $this->belongsTo(GeoDivision::class, 'territory_id');
    }

    public function reviser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revised_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Active fences whose box could hold this point, cheapest possible narrowing.
     * The caller still has to run the exact test — a box is a hint, not an answer.
     */
    public function scopeBoxCovering(Builder $query, float $latitude, float $longitude): Builder
    {
        return $query->active()
            ->whereNotNull('min_lat')
            ->where('min_lat', '<=', $latitude)
            ->where('max_lat', '>=', $latitude)
            ->where('min_lng', '<=', $longitude)
            ->where('max_lng', '>=', $longitude);
    }

    public function containsPoint(float $latitude, float $longitude): bool
    {
        $ring = $this->ring ?? [];

        return $ring !== [] && GeoRing::contains($ring, $latitude, $longitude);
    }

    /**
     * @return array{0: float, 1: float}
     */
    public function centroid(): array
    {
        return GeoRing::centroid($this->ring ?? []);
    }

    public function isDrawn(): bool
    {
        return $this->source === self::SOURCE_DRAWN;
    }

    public function bounds(): array
    {
        return [
            'min_lat' => $this->min_lat,
            'max_lat' => $this->max_lat,
            'min_lng' => $this->min_lng,
            'max_lng' => $this->max_lng,
        ];
    }

    public function sourceLabel(): string
    {
        return static::SOURCE_LABELS[$this->source] ?? $this->source;
    }

    /**
     * Leaflet wants `[lat, lng]`, the opposite of the stored order, so the flip
     * happens here rather than at each point in a Blade template.
     *
     * @return list<array{0: float, 1: float}>
     */
    public function latLngRing(): array
    {
        return array_map(
            fn (array $pair): array => [(float) $pair[1], (float) $pair[0]],
            $this->ring ?? []
        );
    }
}
