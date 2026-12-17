<?php

declare(strict_types=1);

namespace App\Modules\Territory\Models;

use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One rung of Myanmar's administrative ladder: region/state → district → township.
 *
 * A single self-referential table because the ladder is not fixed. The OpenStreetMap
 * snapshot supplies region and township; districts are added by an operator when the
 * structure is described more finely, and a ward rung would follow the same shape.
 *
 * `descendantIds()` is the method every read in this module leans on — it is what
 * turns "my township" into "everything inside my township" — so it caches per
 * instance and walks breadth-first rather than recursing into a query per child.
 */
class GeoDivision extends Model
{
    use KeepsPlatformConnection;

    public const LEVEL_REGION = 'region';

    public const LEVEL_DISTRICT = 'district';

    public const LEVEL_TOWNSHIP = 'township';

    /**
     * @var list<string>
     */
    public const LEVELS = [self::LEVEL_REGION, self::LEVEL_DISTRICT, self::LEVEL_TOWNSHIP];

    /**
     * How deep each rung sits, so overlapping fences can be ranked. A point inside a
     * township is also inside its district and its region, and the specific answer is
     * the one that governs.
     *
     * @var array<string, int>
     */
    public const LEVEL_RANK = [
        self::LEVEL_REGION => 1,
        self::LEVEL_DISTRICT => 2,
        self::LEVEL_TOWNSHIP => 3,
    ];

    /**
     * The Burmese word for each top-level row. တိုင်းဒေသကြီး and ပြည်နယ် sit on the
     * same rung of the ladder, so they are a `kind` and not a level.
     *
     * @var array<string, string>
     */
    public const KINDS = [
        'region' => 'တိုင်းဒေသကြီး',
        'state' => 'ပြည်နယ်',
        'union_territory' => 'ကောင်စီနယ်မြေ',
    ];

    /**
     * @var array<string, string>
     */
    public const LEVEL_LABELS = [
        self::LEVEL_REGION => 'Region / State',
        self::LEVEL_DISTRICT => 'District',
        self::LEVEL_TOWNSHIP => 'Township',
    ];

    /**
     * How deep the ladder may nest, so a misten parent never builds a cycle that the
     * breadth-first walk would follow forever.
     */
    private const MAX_DEPTH = 6;

    protected $table = 'geo_divisions';

    protected $fillable = [
        'parent_id',
        'level',
        'kind',
        'name',
        'name_local',
        'slug',
        'latitude',
        'longitude',
        'position',
        'is_active',
    ];

    /**
     * @var array<int, list<int>>
     */
    protected static array $subtreeCache = [];

    /**
     * A roster of two hundred townships asks for the same handful of regions over and
     * over, so a breadcrumb walk reads each ancestor once per request.
     *
     * @var array<int, static>
     */
    protected static array $ancestorCache = [];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<static>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }

    public function agents(): HasMany
    {
        return $this->hasMany(TerritoryAgent::class, 'territory_id');
    }

    /**
     * The mini-app areas mapped onto this row. A township row usually owns exactly
     * one, because both were built from the same snapshot slugs.
     */
    public function areas(): HasMany
    {
        return $this->hasMany(\App\Modules\MiniApps\Models\Area::class, 'geo_division_id');
    }

    /**
     * The fence drawn around this rung, if one has been. Centroid-only rows are
     * perfectly legal — the ladder works without shapes, it just cannot say what is
     * inside a township until a boundary lands.
     */
    public function boundary(): HasOne
    {
        return $this->hasOne(TerritoryBoundary::class, 'territory_id');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(TerritoryChangeRequest::class, 'territory_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeLevel(Builder $query, string $level): Builder
    {
        return $query->where('level', $level);
    }

    public function scopeRoots(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    public function isTownship(): bool
    {
        return $this->level === self::LEVEL_TOWNSHIP;
    }

    /**
     * @return list<int>
     */
    public function descendantIds(): array
    {
        return static::subtreeIds([(int) $this->id]);
    }

    /**
     * Every id at or below the given rows, breadth-first, one query per rung.
     *
     * @param  array<int|int>  $rootIds
     * @return list<int>
     */
    public static function subtreeIds(array $rootIds): array
    {
        $collected = [];
        $frontier = [];

        foreach ($rootIds as $rootId) {
            $rootId = (int) $rootId;

            if ($rootId <= 0 || isset($collected[$rootId])) {
                continue;
            }

            if (isset(static::$subtreeCache[$rootId])) {
                foreach (static::$subtreeCache[$rootId] as $cached) {
                    $collected[$cached] = true;
                }

                continue;
            }

            $collected[$rootId] = true;
            $frontier[] = $rootId;
        }

        $roots = $frontier;
        $discovered = [];

        for ($depth = 0; $depth < self::MAX_DEPTH && $frontier !== []; $depth++) {
            $children = static::query()->whereIn('parent_id', $frontier)->orderBy('id')->pluck('id')->all();

            $frontier = [];

            foreach ($children as $childId) {
                $childId = (int) $childId;

                if (isset($collected[$childId])) {
                    continue;
                }

                $collected[$childId] = true;
                $discovered[$childId] = true;
                $frontier[] = $childId;
            }
        }

        foreach ($roots as $rootId) {
            static::$subtreeCache[$rootId] = array_keys($collected);
        }

        return array_keys($collected);
    }

    /**
     * Ancestors down to this row, for a breadcrumb that says which state a township
     * belongs to without the caller walking the tree.
     *
     * @return list<static>
     */
    public function path(): array
    {
        $rows = [$this];
        $cursor = $this;

        for ($depth = 0; $depth < self::MAX_DEPTH && $cursor->parent_id !== null; $depth++) {
            $parentId = (int) $cursor->parent_id;
            $cursor = static::$ancestorCache[$parentId] ?? static::query()->find($parentId);

            if ($cursor === null) {
                break;
            }

            static::$ancestorCache[$parentId] = $cursor;
            $rows[] = $cursor;
        }

        return array_reverse($rows);
    }

    public function fullName(): string
    {
        $names = [];

        foreach ($this->path() as $row) {
            $names[] = $row->name;
        }

        return implode(' › ', $names);
    }

    /**
     * The level's English label with the top rung's Burmese word behind it, so an
     * operator sees "Region / State · ပြည်နယ်" rather than a bare slug.
     */
    public function levelLabel(): string
    {
        $label = static::LEVEL_LABELS[$this->level] ?? $this->level;

        if ($this->level === self::LEVEL_REGION && $this->kind !== null) {
            return $label.' · '.(static::KINDS[$this->kind] ?? $this->kind);
        }

        return $label;
    }

    public static function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = \Illuminate\Support\Str::slug($name) ?: 'division';
        $slug = $base;
        $suffix = 2;

        while (static::query()->where('slug', $slug)->when($ignoreId, fn (Builder $q) => $q->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    /**
     * Seeders, the import command and any admin write rebuild or rename the ladder,
     * and a cached subtree or breadcrumb from before the write would keep serving
     * rows and names the caller can no longer see.
     */
    public static function forgetSubtreeCache(): void
    {
        static::$subtreeCache = [];
        static::$ancestorCache = [];
    }
}
