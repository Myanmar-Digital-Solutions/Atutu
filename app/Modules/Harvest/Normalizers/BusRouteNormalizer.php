<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Normalizers;

use App\Modules\Harvest\Contracts\ContentNormalizer;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestDates;
use App\Modules\Harvest\Support\HarvestDraft;
use App\Modules\Harvest\Support\HarvestReader;

/*
 * A bus line as the web describes it.
 *
 * Yangon's YBS network is written down in three places with three vocabularies:
 * OpenStreetMap relations (`ref`, `from`, `to`), the community route sites that
 * keep the Myanmar termini, and an operator's own JSON if they publish one. This
 * reads all three shapes and answers with the four things a rider actually asks —
 * which line, between where, what it costs, and when it runs.
 *
 * The line number column is ten characters, and a relation named
 * "YBS - 1 (Hlegusan -- Zawka)" is not a line number, so the number is pulled out
 * of the label rather than copied from it.
 */
final class BusRouteNormalizer implements ContentNormalizer
{
    public function target(): string
    {
        return 'bus_routes';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function normalize(array $row, HarvestSource $source): ?HarvestDraft
    {
        $line = $this->lineNumber($row);
        $origin = HarvestReader::text($row, ['origin', 'from', 'start', 'terminus_a', 'starting_point'], 180);
        $destination = HarvestReader::text($row, ['destination', 'to', 'end', 'terminus_b', 'final_stop'], 180);

        if ($line === null || $origin === null || $destination === null) {
            return null;
        }

        $stops = $this->stops($row);
        $fare = HarvestReader::number($row, ['fare', 'price', 'ticket_price', 'fares'], 0, 100000);
        $start = HarvestDates::clock(HarvestReader::text($row, ['service_start', 'start_time', 'first_bus', 'from_time'], 20));
        $end = HarvestDates::clock(HarvestReader::text($row, ['service_end', 'end_time', 'last_bus', 'to_time'], 20));

        $fields = array_filter([
            'line_number' => $line,
            'origin' => $origin,
            'destination' => $destination,
            'fare' => $fare,
            'service_start' => $start,
            'service_end' => $end,
            'stops' => $stops,
            'notes' => HarvestReader::text($row, ['notes', 'description', 'route_description', 'operator'], 500),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $confidence = HarvestReader::completeness([
            'line' => $line,
            'termini' => $origin,
            'destination' => $destination,
            'fare' => $fare,
            'stops' => $stops === [] ? null : $stops,
            'service hours' => $start,
            'end' => $end,
        ], 25, 95);

        return HarvestDraft::make(
            externalId: HarvestDraft::id('bus', $line, $origin, $destination),
            title: $line.' · '.$origin.' → '.$destination,
            fields: $fields,
            raw: HarvestDraft::slice($row, ['ref', 'name', 'from', 'to', 'origin', 'destination', 'fare', 'stops']),
        )->with([
            'summary' => $stops === []
                ? 'No stop list in the source'
                : count($stops).' stops listed'.($fare !== null ? ' · fare '.$fare.' Kyats' : ''),
            'source_url' => (string) ($row['_source_url'] ?? $source->url),
            'license' => $source->kind === HarvestSource::KIND_OVERPASS ? 'ODbL (OpenStreetMap)' : null,
            'attribution' => $source->kind === HarvestSource::KIND_OVERPASS ? 'OpenStreetMap contributors' : null,
            'confidence' => $confidence,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function lineNumber(array $row): ?string
    {
        $raw = HarvestReader::text($row, ['line_number', 'line', 'ref', 'number', 'route_no', 'name'], 120);

        if ($raw === null) {
            return null;
        }

        // "YBS - 12 (Shwe Pyi Thar -- Sule)" is line 12; "D(17)" stays as typed.
        if (preg_match('/\b(\d{1,3}[A-Za-z]?)\b/u', $raw, $matches) === 1) {
            return substr($matches[1], 0, 10);
        }

        return substr($raw, 0, 10);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function stops(array $row): array
    {
        $raw = $row['stops'] ?? $row['stop_list'] ?? $row['via'] ?? null;

        if (is_array($raw)) {
            $names = [];

            foreach ($raw as $stop) {
                if (is_string($stop) && trim($stop) !== '') {
                    $names[] = trim($stop);
                } elseif (is_array($stop)) {
                    $name = trim((string) ($stop['name'] ?? $stop['stop'] ?? ''));

                    if ($name !== '') {
                        $names[] = $name;
                    }
                }
            }

            return array_values(array_unique($names));
        }

        if (is_string($raw)) {
            $parts = preg_split('/\s*[→>;|,]\s*/u', $raw) ?: [];

            return array_values(array_unique(array_filter(array_map('trim', $parts))));
        }

        return [];
    }
}
