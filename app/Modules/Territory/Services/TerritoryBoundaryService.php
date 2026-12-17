<?php

declare(strict_types=1);

namespace App\Modules\Territory\Services;

use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Territory\Models\TerritoryBoundary;
use App\Modules\Territory\Support\GeoRing;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

/**
 * Where a point is, in the platform's own terms.
 *
 * Two answers are useful and they are not the same question. `divisionFor()` says
 * which rung of the ladder a GPS fix falls inside, deepest first, and works without
 * any agent in sight. `coversSeat()` asks the narrower question an agent's write
 * needs answered: is this inside *the ground you were appointed to*, which is that
 * seat's own territory plus whatever hangs below it.
 *
 * A fence that has never been drawn is not the same as a fence that excludes.
 * `coversSeat()` answers the coordinate question only — it says nothing about a seat
 * whose ground has no outline yet. That is what `seatHasFence()` is for, and a caller
 * that must not over-refuse asks both: with no line on file, belonging stays with the
 * ladder, so appointing somebody over a township whose outline has not arrived yet
 * keeps their authority intact rather than silently revoking it.
 */
class TerritoryBoundaryService
{
    /**
     * Store or replace the ring for one rung.
     *
     * @param  array<array-key, mixed>  $ring
     */
    public function put(
        GeoDivision $territory,
        array $ring,
        string $source = TerritoryBoundary::SOURCE_DRAWN,
        ?int $osmRelationId = null,
        ?User $reviser = null,
    ): TerritoryBoundary {
        $boundary = TerritoryBoundary::query()->firstOrNew(['territory_id' => $territory->id]);

        $boundary->fill([
            'source' => $source,
            'osm_relation_id' => $osmRelationId,
            'ring' => $ring,
            'is_active' => true,
        ]);

        if ($source === TerritoryBoundary::SOURCE_DRAWN) {
            $boundary->forceFill([
                'revised_by' => $reviser?->id,
                'revised_at' => now(),
            ]);
        }

        $boundary->save();

        GeoDivision::forgetSubtreeCache();

        return $boundary;
    }

    /**
     * The deepest rung whose fence holds this point, or null when no outline does.
     */
    public function divisionFor(float $latitude, float $longitude): ?GeoDivision
    {
        $candidates = $this->candidates($latitude, $longitude);

        $matched = $candidates->filter(
            fn (TerritoryBoundary $boundary): bool => $boundary->containsPoint($latitude, $longitude)
        );

        if ($matched->isEmpty()) {
            return null;
        }

        // A township sits inside a district inside a region, so several fences answer
        // at once and the most specific one is the operative answer.
        return $matched
            ->sortBy(fn (TerritoryBoundary $boundary): int => -GeoDivision::LEVEL_RANK[$boundary->territory->level])
            ->first()
            ->territory;
    }

    /**
     * Every rung a point falls inside, most specific first — the ladder as it reads
     * on the ground rather than as it was drawn.
     *
     * @return Collection<int, GeoDivision>
     */
    public function pathFor(float $latitude, float $longitude): Collection
    {
        return $this->candidates($latitude, $longitude)
            ->filter(fn (TerritoryBoundary $boundary): bool => $boundary->containsPoint($latitude, $longitude))
            ->sortBy(fn (TerritoryBoundary $boundary): int => -GeoDivision::LEVEL_RANK[$boundary->territory->level])
            ->map(fn (TerritoryBoundary $boundary): GeoDivision => $boundary->territory)
            ->values();
    }

    public function coversSeat(TerritoryAgent $seat, float $latitude, float $longitude): bool
    {
        $fenced = $this->candidates($latitude, $longitude)
            ->filter(fn (TerritoryBoundary $boundary): bool => $boundary->containsPoint($latitude, $longitude))
            ->pluck('territory_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($fenced === []) {
            return false;
        }

        return array_intersect($fenced, $seat->visibleTerritoryIds()) !== [];
    }

    /**
     * Whether any drawn outline answers for this seat at all. A screen says "your
     * fence is not on the map yet" rather than "nothing you do is inside it", which
     * would be a wrong and frightening thing to tell a township agent.
     */
    public function seatHasFence(TerritoryAgent $seat): bool
    {
        return TerritoryBoundary::query()
            ->active()
            ->whereIn('territory_id', $seat->visibleTerritoryIds())
            ->exists();
    }

    /**
     * @return Collection<int, TerritoryBoundary>
     */
    private function candidates(float $latitude, float $longitude): Collection
    {
        return TerritoryBoundary::query()
            ->with('territory')
            ->boxCovering($latitude, $longitude)
            ->get();
    }

    /**
     * Rungs with no outline yet, so the admin map can show what is still guesswork.
     *
     * @return Collection<int, GeoDivision>
     */
    public function withoutBoundary(int $limit = 50): Collection
    {
        return GeoDivision::query()
            ->active()
            ->whereDoesntHave('boundary', fn ($query) => $query->where('is_active', true))
            ->orderBy('level')
            ->orderBy('name')
            ->limit($limit)
            ->get();
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        $bySource = TerritoryBoundary::query()->active()->pluck('source')->countBy();

        return [
            'drawn' => (int) ($bySource[TerritoryBoundary::SOURCE_DRAWN] ?? 0),
            'osm' => (int) ($bySource[TerritoryBoundary::SOURCE_OSM] ?? 0),
            'total' => TerritoryBoundary::query()->active()->count(),
            'territories' => GeoDivision::query()->active()->count(),
            'largest' => (float) TerritoryBoundary::query()->max('area_km2'),
        ];
    }

    /**
     * The ring a map editor needs, already flipped to Leaflet's `[lat, lng]`.
     *
     * @param  array<array-key, mixed>  $ring
     * @return list<array{0: float, 1: float}>
     */
    public static function toLatLng(array $ring): array
    {
        return array_map(
            fn (array $pair): array => [(float) $pair[1], (float) $pair[0]],
            GeoRing::normalise($ring)
        );
    }
}
