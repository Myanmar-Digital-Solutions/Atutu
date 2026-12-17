<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Normalizers;

use App\Modules\Harvest\Contracts\ContentNormalizer;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestCategories;
use App\Modules\Harvest\Support\HarvestDraft;
use App\Modules\Harvest\Support\HarvestHours;
use App\Modules\Harvest\Support\HarvestReader;
use App\Modules\MiniApps\Models\Business;
use Illuminate\Support\Str;

/*
 * A map entry into a business page.
 *
 * OpenStreetMap says what a place is; the app needs what a member can act on —
 * a name, a phone, an address, hours. So this reads the tags that carry those,
 * drops the ones that do not, and scores what is left. A named shell with no way
 * to contact it still queues, at a confidence low enough that the queue flags it
 * instead of burying it.
 *
 * Deliberately absent: ratings and prices. Neither is a fact a map can state, and
 * Atutu would be publishing a star it made up.
 */
final class BusinessNormalizer implements ContentNormalizer
{
    public function target(): string
    {
        return 'businesses';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function normalize(array $row, HarvestSource $source): ?HarvestDraft
    {
        $name = HarvestReader::text($row, ['name', 'shop', 'amenity', 'title', 'business_name', 'operator'], 160);

        if ($name === null || mb_strlen($name) < 2) {
            return null;
        }

        $tagged = HarvestReader::any($row, ['amenity', 'shop', 'tourism', 'craft', 'office', 'leisure', 'category'], 60);
        $website = HarvestReader::url($row, ['website', 'url', 'contact:website', 'www']);
        $facebook = HarvestReader::url($row, ['facebook', 'contact:facebook', 'social:facebook']);
        $phone = HarvestReader::phone($row, ['phone', 'contact:phone', 'call', 'tel']);
        $whatsapp = HarvestReader::phone($row, ['contact:whatsapp', 'whatsapp']);
        $address = $this->address($row);
        $hours = HarvestHours::fromString(HarvestReader::text($row, ['opening_hours', 'hours', 'open_hours'], 200));

        $fields = array_filter([
            'name' => $name,
            'name_local' => HarvestReader::text($row, ['name:my', 'name_my', 'local_name'], 160),
            'category' => HarvestCategories::business($tagged, $name),
            'subcategory' => $this->subcategory(HarvestCategories::business($tagged, $name), $tagged),
            'business_type' => null,
            'description' => HarvestReader::text($row, ['description', 'note', 'short_description'], 900),
            'phone' => $phone,
            'secondary_phone' => null,
            'whatsapp' => $whatsapp,
            'website_url' => $website,
            'facebook_url' => $facebook,
            'instagram_url' => HarvestReader::url($row, ['instagram', 'contact:instagram']),
            'address' => $address,
            'landmark' => HarvestReader::text($row, ['addr:full', 'full_address', 'landmark'], 300),
            'latitude' => HarvestReader::decimal($row, ['latitude', 'lat', 'center.lat'], -90, 90),
            'longitude' => HarvestReader::decimal($row, ['longitude', 'lon', 'lng', 'center.lon'], -180, 180),
            'opening_hours' => $hours,
            'tags' => HarvestReader::list($row, ['tags', 'keywords', 'cuisine', 'amenity'], 10),
            'timezone' => (string) config('atutu.mini_apps.timezone', 'Asia/Yangon'),
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        // A page that cannot be found on a map or contacted is not worth a slot.
        if ($address === null && ! isset($fields['latitude'])) {
            return null;
        }

        $confidence = HarvestReader::completeness([
            'name' => $fields['name'] ?? null,
            'category' => $fields['category'] ?? null,
            'phone' => $phone,
            'address' => $address,
            'coordinates' => $fields['latitude'] ?? null,
            'hours' => $hours,
            'website' => $website,
            'description' => $fields['description'] ?? null,
        ], 20, 95);

        return HarvestDraft::make(
            externalId: (string) ($row['_external_id'] ?? $source->slug.'/'.mb_strtolower($name)),
            title: $name,
            fields: $fields,
            raw: HarvestDraft::slice($row, ['name', 'addr:street', 'addr:housenumber', 'amenity', 'shop', 'phone', 'website', 'opening_hours']),
        )->with([
            'summary' => $this->summary($fields),
            'source_url' => (string) ($row['_source_url'] ?? $website ?? $source->url),
            'license' => $source->kind === HarvestSource::KIND_OVERPASS ? 'ODbL (OpenStreetMap)' : null,
            'attribution' => $source->kind === HarvestSource::KIND_OVERPASS ? 'OpenStreetMap contributors' : null,
            'confidence' => $confidence,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function address(array $row): ?string
    {
        $flat = HarvestReader::text($row, ['addr:full', 'address', 'full_address'], 300);

        if ($flat !== null) {
            return $flat;
        }

        $parts = array_filter([
            HarvestReader::text($row, ['addr:housenumber', 'house_number'], 20),
            HarvestReader::text($row, ['addr:street', 'street'], 120),
            HarvestReader::text($row, ['addr:suburb', 'neighbourhood', 'ward', 'block'], 80),
            HarvestReader::text($row, ['addr:city', 'city', 'town'], 60),
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    private function subcategory(string $category, ?string $tagged): ?string
    {
        $value = mb_strtolower(trim((string) $tagged));

        if ($value === '') {
            return null;
        }

        $candidate = str_replace([' ', '-'], '_', $value);
        $options = Business::SUBCATEGORIES[$category] ?? [];

        // A subcategory is only meaningful inside its own category, and a key the
        // filter bars do not list would make the business unfindable.
        foreach (array_keys($options) as $key) {
            if ($key === $candidate || str_contains($candidate, (string) $key)) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function summary(array $fields): string
    {
        $bits = [];

        if (isset($fields['category'])) {
            $bits[] = Business::CATEGORY_LABELS[$fields['category']] ?? ucfirst((string) $fields['category']);
        }

        if (isset($fields['address'])) {
            $bits[] = (string) $fields['address'];
        }

        if (isset($fields['phone'])) {
            $bits[] = 'Tel '.$fields['phone'];
        }

        return Str::limit(implode(' · ', $bits), 300, '');
    }
}
