<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Connectors;

use App\Modules\Harvest\Contracts\HarvestConnector;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestHttp;
use Illuminate\Support\Str;
use RuntimeException;

/*
 * OpenStreetMap, through its Overpass API.
 *
 * OSM is the one map dataset Atutu may read and repeat under its licence, and
 * Overpass is how a query — "every licensed taxi rank inside Yangon" — comes back
 * as data instead of a basemap tile. The response is flattened to one row per
 * element with its tags lifted alongside it, because a normalizer should read
 * `name` and `addr:street` as fields, not dig through an OSM envelope.
 *
 * The `type/id` pair becomes the external id, so the same node re-queried next
 * month is recognised rather than duplicated.
 */
final class OverpassConnector implements HarvestConnector
{
    public function __construct(private readonly HarvestHttp $http) {}

    public function kind(): string
    {
        return HarvestSource::KIND_OVERPASS;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(HarvestSource $source): array
    {
        $query = trim((string) $source->query);

        if ($query === '') {
            throw new RuntimeException('This Overpass source has no query.');
        }

        $endpoint = (string) config('harvest.endpoints.overpass');
        $response = $this->http->post($endpoint, $source->allowedHosts(), ['data' => $query]);

        if ($response->failed()) {
            throw new RuntimeException('Overpass answered with '.$response->status().'.');
        }

        $elements = (array) $response->json('elements', []);
        $rows = [];

        foreach ($elements as $element) {
            if (! is_array($element) || ! isset($element['type'], $element['id'])) {
                continue;
            }

            $tags = (array) ($element['tags'] ?? []);

            $rows[] = array_merge($tags, [
                '_osm_id' => (string) $element['id'],
                '_osm_kind' => (string) $element['type'],
                '_external_id' => $element['type'].'/'.$element['id'],
                '_name' => (string) ($tags['name'] ?? Str::limit((string) ($tags['shop'] ?? $tags['amenity'] ?? 'unnamed'), 60)),
                'latitude' => $element['lat'] ?? ($element['center']['lat'] ?? null),
                'longitude' => $element['lon'] ?? ($element['center']['lon'] ?? null),
                '_source_url' => 'https://www.openstreetmap.org/'.$element['type'].'/'.$element['id'],
            ]);
        }

        return $rows;
    }
}
