<?php

declare(strict_types=1);

namespace App\Modules\Territory\Console\Commands;

use App\Modules\MiniApps\Models\Area;
use App\Modules\Territory\Models\GeoDivision;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Loads Myanmar's administrative ladder from the OpenStreetMap snapshot the
 * repository already keeps.
 *
 * The snapshot is the only nationwide township list in this checkout, and it carries
 * the Burmese name for each township, which no English-only source does. It has no
 * district rung, so districts stay operator work: this command never invents a level
 * the data cannot support, and an agent may be appointed to a region or a township
 * while districts are added underneath.
 *
 * Re-running is safe. Rows are matched by slug and written again in full, so a
 * refreshed snapshot updates spellings instead of stacking duplicates.
 */
class ImportGeography extends Command
{
    protected $signature = 'territory:import-geography
                            {--file= : A townships.json snapshot other than the one in database/data/yangon-osm.}
                            {--region= : Only the townships of one region, by slug or English name.}
                            {--dry-run : Report what would be written without touching the database.}';

    protected $description = 'Build the state/region → township ladder and map the mini-app areas onto it';

    /**
     * The English name, the Burmese name and the constitutional kind of each top
     * rung. The snapshot gives English and a slug but no Burmese name for a region,
     * and "Region" versus "State" is a fact about the country, not a label to guess
     * from a filename, so all three are stated here once.
     */
    private const REGIONS = [
        'ayeyarwady' => ['Ayeyarwady', 'ဧရာဝတီတိုင်းဒေသကြီး', 'region'],
        'bago-region' => ['Bago', 'ပဲခူးတိုင်းဒေသကြီး', 'region'],
        'chin' => ['Chin', 'ချင်းပြည်နယ်', 'state'],
        'kachin-state' => ['Kachin', 'ကချင်ပြည်နယ်', 'state'],
        'kayah-state' => ['Kayah', 'ကယားပြည်နယ်', 'state'],
        'kayin-state' => ['Kayin', 'ကရင်ပြည်နယ်', 'state'],
        'magway' => ['Magway', 'မကွေးတိုင်းဒေသကြီး', 'region'],
        'mandalay' => ['Mandalay', 'မန္တလေးတိုင်းဒေသကြီး', 'region'],
        'mon-state' => ['Mon', 'မွန်ပြည်နယ်', 'state'],
        'naypyitaw-union-territory' => ['Nay Pyi Taw', 'နေပြည်တော် ကောင်စီနယ်မြေ', 'union_territory'],
        'rakhine' => ['Rakhine', 'ရခိုင်ပြည်နယ်', 'state'],
        'sagaing-region' => ['Sagaing', 'စစ်ကိုင်းတိုင်းဒေသကြီး', 'region'],
        'shan-state' => ['Shan', 'ရှမ်းပြည်နယ်', 'state'],
        'tanintharyi-region' => ['Tanintharyi', 'တနင်္သာရီတိုင်းဒေသကြီး', 'region'],
        'yangon' => ['Yangon', 'ရန်ကုန်တိုင်းဒေသကြီး', 'region'],
    ];

    /**
     * The one place where `areas` knows a township by a different slug than the
     * snapshot does, mirrored from ImportYangonPlaces so the bridge lands on the
     * same row the directory uses.
     */
    private const AREA_ALIASES = [
        'kamaryut-township' => 'kamayut',
    ];

    public function handle(): int
    {
        // The nationwide snapshot is far over the default memory limit once decoded.
        ini_set('memory_limit', '2G');

        $path = $this->option('file') ?: database_path('data/yangon-osm/townships.json');

        if (! File::isFile($path)) {
            $this->error("Snapshot missing at {$path}. Run: php database/data/yangon-osm/refresh.php");

            return self::FAILURE;
        }

        $snapshot = json_decode((string) File::get($path), true);

        if (! is_array($snapshot) || ! isset($snapshot['townships']) || ! is_array($snapshot['townships'])) {
            $this->error('Snapshot file is malformed; regenerate it with refresh.php.');

            return self::FAILURE;
        }

        $townships = $this->scopeToRegion($snapshot['townships']);
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun) {
            GeoDivision::forgetSubtreeCache();
        }

        $regionIds = [];
        $regionPosition = 0;
        $townshipCount = 0;

        foreach ($townships as $position => $row) {
            $regionSlug = (string) ($row['region_slug'] ?? '');
            $englishRegion = (string) ($row['city'] ?? 'Unassigned');

            if ($regionSlug === '') {
                $regionSlug = Str::slug($englishRegion) ?: 'unassigned';
            }

            if (! isset($regionIds[$regionSlug])) {
                $regionIds[$regionSlug] = $this->ensureRegion($regionSlug, $englishRegion, ++$regionPosition, $dryRun);
            }

            $slug = (string) ($row['slug'] ?? '');

            if ($slug === '') {
                continue;
            }

            $this->ensureTownship([
                'slug' => $slug,
                'name' => (string) ($row['name'] ?? $slug),
                'name_local' => $row['name_local'] ?? null,
                'parent_id' => $regionIds[$regionSlug],
                'latitude' => $row['latitude'] ?? null,
                'longitude' => $row['longitude'] ?? null,
                'position' => $position,
            ], $dryRun);

            ++$townshipCount;
        }

        $bridged = $this->bridgeAreas($dryRun);

        $this->components->info(sprintf(
            '%s %d townships under %d regions; %d areas bridged.',
            $dryRun ? 'Would write' : 'Wrote',
            $townshipCount,
            count($regionIds),
            $bridged,
        ));

        return self::SUCCESS;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function scopeToRegion(array $townships): array
    {
        $wanted = trim((string) $this->option('region'));

        if ($wanted === '') {
            return $townships;
        }

        $needle = Str::lower($wanted);

        $scoped = array_values(array_filter(
            $townships,
            fn (array $row): bool => Str::lower((string) ($row['region_slug'] ?? '')) === $needle
                || Str::lower((string) ($row['city'] ?? '')) === $needle,
        ));

        if ($scoped === []) {
            throw ValidationException::withMessages([
                'region' => ['No township in the snapshot belongs to "'.$wanted.'".'],
            ]);
        }

        return $scoped;
    }

    /**
     * @return array<int, string>
     */
    private function regionFacts(string $slug, string $english): array
    {
        $known = self::REGIONS[$slug] ?? null;

        if ($known !== null) {
            return $known;
        }

        // A snapshot that names a region this list has not been told about is still
        // a region: write the English name the data gives and leave the Burmese name
        // and the kind for an operator, rather than guessing either.
        return [$english, null, null];
    }

    private function ensureRegion(string $slug, string $english, int $position, bool $dryRun): int
    {
        [$name, $nameLocal, $kind] = $this->regionFacts($slug, $english);

        $row = GeoDivision::query()->where('slug', $slug)->first();

        if ($row === null) {
            if ($dryRun) {
                return 0;
            }

            return (int) GeoDivision::query()->create([
                'parent_id' => null,
                'level' => GeoDivision::LEVEL_REGION,
                'kind' => $kind,
                'name' => $name,
                'name_local' => $nameLocal,
                'slug' => $slug,
                'position' => $position,
                'is_active' => true,
            ])->id;
        }

        if (! $dryRun) {
            // An operator's spelling wins over the snapshot's, and the kind is only
            // filled when nothing is recorded: re-running the import must never
            // undo a correction made in the admin console.
            $row->forceFill([
                'level' => GeoDivision::LEVEL_REGION,
                'name' => $row->name === $english ? $name : $row->name,
                'name_local' => $row->name_local ?? $nameLocal,
                'kind' => $row->kind ?? $kind,
            ])->save();
        }

        return (int) $row->id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function ensureTownship(array $payload, bool $dryRun): void
    {
        $row = GeoDivision::query()->where('slug', $payload['slug'])->first();

        $attributes = [
            'parent_id' => $payload['parent_id'],
            'level' => GeoDivision::LEVEL_TOWNSHIP,
            'kind' => null,
            'name' => $payload['name'],
            'name_local' => $payload['name_local'],
            'latitude' => $payload['latitude'],
            'longitude' => $payload['longitude'],
            'position' => (int) $payload['position'],
            'is_active' => true,
        ];

        if ($row === null) {
            if ($dryRun) {
                return;
            }

            GeoDivision::query()->create($attributes + ['slug' => $payload['slug']]);

            return;
        }

        if ($dryRun) {
            return;
        }

        // The snapshot only knows the region, so a township an operator has since
        // hung on a district is left where the operator put it. Re-running the
        // import refreshes names and coordinates, not the shape of the ladder.
        if ((int) $row->parent_id !== (int) $payload['parent_id'] && $this->districtLevel((int) $row->parent_id)) {
            unset($attributes['parent_id']);
        }

        $row->forceFill($attributes)->save();
    }

    private function districtLevel(int $divisionId): bool
    {
        return $divisionId > 0 && GeoDivision::query()->whereKey($divisionId)
            ->where('level', GeoDivision::LEVEL_DISTRICT)
            ->exists();
    }

    /**
     * Point each mini-app area at the administrative row it was built from, so the
     * directory's own `area_id` answers "which township is this shop in".
     */
    private function bridgeAreas(bool $dryRun): int
    {
        $bridged = 0;

        foreach (Area::query()->get(['id', 'slug', 'geo_division_id']) as $area) {
            $slug = self::AREA_ALIASES[$area->slug] ?? $area->slug;
            $division = GeoDivision::query()->where('slug', $slug)->first();

            if ($division === null) {
                continue;
            }

            if ((int) $area->geo_division_id === (int) $division->id) {
                ++$bridged;

                continue;
            }

            if (! $dryRun) {
                $area->forceFill(['geo_division_id' => $division->id])->save();
            }

            ++$bridged;
        }

        return $bridged;
    }
}
