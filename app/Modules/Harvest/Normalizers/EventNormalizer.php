<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Normalizers;

use App\Modules\Harvest\Contracts\ContentNormalizer;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestCategories;
use App\Modules\Harvest\Support\HarvestDates;
use App\Modules\Harvest\Support\HarvestDraft;
use App\Modules\Harvest\Support\HarvestReader;
use Illuminate\Support\Carbon;

/*
 * A public event from somebody else's listing.
 *
 * `booking_events` will not hold a row without a venue, a city and an organiser,
 * and half the pages on the internet will not give you all three — a festival
 * announcement names the stage but not who put it up. Rather than inventing an
 * organiser, this refuses the row: an admin can type a name in three seconds, and
 * a fabricated one is a lie on a page where a member is about to buy a ticket.
 *
 * The dates are the part that must not be guessed either, so a listing that gives
 * no start time is dropped here instead of queuing a show with no day.
 */
final class EventNormalizer implements ContentNormalizer
{
    public function target(): string
    {
        return 'events';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function normalize(array $row, HarvestSource $source): ?HarvestDraft
    {
        $title = HarvestReader::text($row, ['title', 'name', 'event_name', 'event', 'summary'], 160);
        $venue = HarvestReader::text($row, ['venue_name', 'venue', 'location', 'place', 'city_center'], 160);
        $city = HarvestReader::text($row, ['city', 'town', 'location_city', 'address_locality'], 120)
            ?? $this->cityFromVenue($venue);
        $organizer = HarvestReader::text($row, ['organizer_name', 'organizer', 'promoter', 'host', 'by'], 160);

        $starts = HarvestDates::parse(
            HarvestReader::text($row, ['starts_at', 'start_date', 'date', 'datetime', 'start', 'event_date', 'startTime'], 120),
            $this->timezone($row),
        );

        if ($title === null || $venue === null || $city === null || $organizer === null || $starts === null) {
            return null;
        }

        // A show is listed for a day, not a decade; a stale page is not content.
        $horizon = (int) config('harvest.targets.events.max_days_ahead', 240);

        if ($starts->gt(Carbon::now()->addDays(max(1, $horizon)))) {
            return null;
        }

        $ends = HarvestDates::parse(
            HarvestReader::text($row, ['ends_at', 'end_date', 'finish', 'event_end_date', 'endTime'], 120),
            $this->timezone($row),
        );

        if ($ends !== null && $ends->lt($starts)) {
            $ends = null;
        }

        $category = HarvestCategories::event(implode(' ', array_filter([
            $title,
            HarvestReader::text($row, ['category', 'type', 'kind', 'tags'], 120),
        ])));
        $description = HarvestReader::text($row, ['description', 'details', 'long_desc', 'summary', 'content'], 4000);
        $image = HarvestReader::url($row, ['cover_image_url', 'image', 'image_url', 'thumb', 'poster', 'featured_image']);

        $fields = array_filter([
            'title' => $title,
            'description' => $description,
            'category' => $category,
            'cover_image_url' => $image,
            'venue_name' => $venue,
            'address' => HarvestReader::text($row, ['address', 'street', 'full_address', 'location_address'], 255),
            'city' => $city,
            'latitude' => HarvestReader::decimal($row, ['latitude', 'lat', 'geo:lat'], -90, 90),
            'longitude' => HarvestReader::decimal($row, ['longitude', 'lng', 'lon', 'geo:lon'], -180, 180),
            'timezone' => $this->timezone($row),
            'starts_at' => $starts->toDateTimeString(),
            'ends_at' => $ends?->toDateTimeString(),
            'doors_open_at' => HarvestDates::parse(
                HarvestReader::text($row, ['doors_open_at', 'doors', 'opens_at'], 60),
                $this->timezone($row),
            )?->toDateTimeString(),
            'organizer_name' => $organizer,
            'age_limit' => HarvestReader::number($row, ['age_limit', 'minimum_age', 'age'], 0, 99),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $confidence = HarvestReader::completeness([
            'title' => $title,
            'venue' => $venue,
            'city' => $city,
            'organizer' => $organizer,
            'starts' => $starts->toDateTimeString(),
            'ends' => $ends,
            'description' => $description,
            'category' => $category,
            'image' => $image,
            'address' => $fields['address'] ?? null,
        ], 30, 95);

        return HarvestDraft::make(
            externalId: HarvestDraft::id('event', $title, $starts->toDateString(), $venue),
            title: $title,
            fields: $fields,
            raw: HarvestDraft::slice($row, [
                'title', 'name', 'venue', 'location', 'organizer', 'date', 'start_date',
                'starts_at', 'ends_at', 'description', 'category', 'image', 'url',
            ]),
        )->with([
            'summary' => $starts->format('D j M Y, g:i a').' · '.$venue.', '.$city,
            'source_url' => HarvestReader::url($row, ['url', 'link', 'event_url', 'canonical_url', '_source_url'])
                ?? $source->url,
            'license' => null,
            'attribution' => $organizer,
            'confidence' => $confidence,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function timezone(array $row): string
    {
        $tz = HarvestReader::text($row, ['timezone', 'tz'], 64);

        if ($tz !== null && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }

        return (string) config('atutu.mini_apps.timezone', 'Asia/Yangon');
    }

    /**
     * "Function Hall, Yangon" tells you the city even when the listing has no
     * separate field for it. Only a known Myanmar city is read out of a venue —
     * guessing from the last word is how a hall named "The Junction" becomes a town.
     */
    private function cityFromVenue(?string $venue): ?string
    {
        if ($venue === null) {
            return null;
        }

        foreach (config('market_prices.regions', []) as $region) {
            $name = is_array($region) ? (string) ($region['name'] ?? '') : (string) $region;

            if ($name !== '' && preg_match('/(?<![\p{L}])'.preg_quote($name, '/').'(?![\p{L}])/iu', $venue) === 1) {
                return mb_convert_case($name, MB_CASE_TITLE);
            }
        }

        foreach (['Yangon', 'Mandalay', 'Naypyidaw', 'Taunggyi', 'Mawlamyine', 'Pathein', 'Bago', 'Monywa', 'Myitkyina'] as $name) {
            if (mb_stripos($venue, $name) !== false) {
                return $name;
            }
        }

        return null;
    }
}
