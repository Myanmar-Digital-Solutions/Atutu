<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A slug for something the platform has never seen, without a collision.
 *
 * Harvested names repeat — two salons on the same street are both "Beauty Salon" —
 * and a unique index would fail the whole run on the second one. The suffix is what
 * lets a duplicate in as its own row for an admin to tell apart, instead of
 * silently dropping content.
 */
final class HarvestSlugs
{
    /**
     * @param  class-string<Model>  $model
     */
    public static function unique(
        string $value,
        string $model,
        ?int $ignoreId = null,
        string $column = 'slug',
        int $limit = 180,
    ): string {
        $base = Str::slug($value);

        if ($base === '') {
            $base = 'harvest-'.substr(hash('crc32b', $value), 0, 8);
        }

        $base = substr($base, 0, $limit - 6);
        $slug = $base;
        $suffix = 2;

        while (self::taken($model, $column, $slug, $ignoreId)) {
            $slug = substr($base, 0, $limit - 8).'-'.(string) $suffix;
            $suffix++;

            if ($suffix > 50) {
                $slug = substr($base, 0, $limit - 12).'-'.(string) substr((string) now()->timestamp, -6);

                break;
            }
        }

        return $slug;
    }

    /**
     * @param  class-string<Model>  $model
     */
    private static function taken(string $model, string $column, string $slug, ?int $ignoreId): bool
    {
        $query = $model::query()
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where($column, $slug);

        // A retired business still holds its slug, so it has to be counted —
        // but only where the table actually keeps deleted rows.
        if (in_array(SoftDeletes::class, class_uses($model), true)) {
            $query->withTrashed();
        }

        return $query->exists();
    }
}
