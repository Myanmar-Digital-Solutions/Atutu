<?php

namespace App\Modules\MiniApps\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BusRoute extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'line_number',
        'origin',
        'destination',
        'fare',
        'service_start',
        'service_end',
        'stops',
        'notes',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fare' => 'integer',
            'stops' => 'array',
            'stop_details' => 'array',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('id');
    }

    /**
     * Match every whitespace-separated term against the line number, termini,
     * stop list or notes. Wildcards typed by the user are treated literally.
     *
     * The stop columns are JSON, and MariaDB keeps JSON as `longtext` with a
     * binary collation — a bare LIKE there is case-sensitive, so a member
     * typing "insein" found nothing while SQLite matched "Insein Market". The
     * cast plus `lower()` on both sides makes every engine compare alike.
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $terms = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach (array_slice($terms, 0, 8) as $part) {
            $pattern = '%'.self::escapeLike($part).'%';

            $query->where(function (Builder $query) use ($pattern): void {
                $query->whereRaw("line_number like ? escape '!'", [$pattern])
                    ->orWhereRaw("origin like ? escape '!'", [$pattern])
                    ->orWhereRaw("destination like ? escape '!'", [$pattern])
                    ->orWhereRaw("notes like ? escape '!'", [$pattern])
                    ->orWhereRaw("lower(cast(stops as char)) like lower(?) escape '!'", [$pattern])
                    ->orWhereRaw("lower(cast(stop_details as char)) like lower(?) escape '!'", [$pattern]);
            });
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    public function stopList(): array
    {
        $stops = $this->stops;

        if (is_array($stops)) {
            $names = array_values(array_filter(
                array_map(static fn ($stop) => is_string($stop) ? trim($stop) : '', $stops),
                static fn (string $stop) => $stop !== '',
            ));

            if ($names !== []) {
                return $names;
            }
        }

        return array_map(static fn (array $stop) => $stop['name'], $this->stopDetails());
    }

    /**
     * Normalised stop detail rows: name plus whichever of road, township,
     * English labels and coordinates the snapshot provided.
     *
     * @return list<array<string, string|float>>
     */
    public function stopDetails(): array
    {
        $details = $this->stop_details;

        if (! is_array($details)) {
            return [];
        }

        $out = [];

        foreach ($details as $entry) {
            if (is_string($entry)) {
                $entry = ['name' => $entry];
            }

            if (! is_array($entry)) {
                continue;
            }

            $name = trim((string) ($entry['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $stop = ['name' => $name];

            foreach (['road', 'township', 'name_en', 'road_en', 'township_en'] as $field) {
                $value = trim((string) ($entry[$field] ?? ''));

                if ($value !== '') {
                    $stop[$field] = $value;
                }
            }

            foreach (['lat', 'lng'] as $field) {
                if (isset($entry[$field]) && is_numeric($entry[$field])) {
                    $stop[$field] = (float) $entry[$field];
                }
            }

            $out[] = $stop;
        }

        return $out;
    }

    /**
     * Escape LIKE wildcards with `!`, which both MySQL and SQLite accept in an
     * ESCAPE clause (backslash is not portable: SQLite ignores it by default).
     */
    public static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
