<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Publishers;

use App\Modules\Harvest\Contracts\ContentPublisher;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Publishers\Concerns\MapsPayload;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Harvest\Support\PublishResult;
use App\Modules\MiniApps\Models\BusRoute;
use Illuminate\Database\Eloquent\Model;

/*
 * Writing an approved bus line.
 *
 * A route is keyed by the three things a rider reads — line, first stop, last stop —
 * which is also the unique index on the table. That matters here more than anywhere:
 * the same line is republished by six community pages, and a second "1 (Sule --
 * Hlegu)" would look like a real alternative route rather than the same one twice.
 *
 * So a re-harvest updates the fare, the hours and the stop list of the row that is
 * already there. `is_active` and `position` belong to the guide's own ordering and
 * are never touched.
 */
final class BusRoutePublisher implements ContentPublisher
{
    use MapsPayload;

    private const FIELDS = [
        'line_number',
        'origin',
        'destination',
        'fare',
        'service_start',
        'service_end',
        'stops',
        'notes',
    ];

    public function target(): string
    {
        return HarvestTargets::BUS_ROUTE;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function findExisting(string $externalId, array $payload): ?Model
    {
        $line = $this->string($payload, 'line_number', 10);
        $origin = $this->string($payload, 'origin', 180);
        $destination = $this->string($payload, 'destination', 180);

        if ($line === null || $origin === null || $destination === null) {
            return null;
        }

        return BusRoute::query()
            ->where('line_number', $line)
            ->where('origin', $origin)
            ->where('destination', $destination)
            ->first();
    }

    public function publish(HarvestItem $item): PublishResult
    {
        $payload = (array) $item->payload;
        $fields = $this->only($payload, self::FIELDS);

        foreach (['line_number', 'origin', 'destination'] as $required) {
            if (($fields[$required] ?? '') === '') {
                throw new \RuntimeException('A bus route needs a line number and two termini.');
            }
        }

        $fields['line_number'] = $this->clip($fields['line_number'], 10);

        if (array_key_exists('stops', $fields)) {
            $names = $this->stopNames($fields['stops']);

            // A source that lists no stops says nothing about the stops; it does
            // not say the route has none. Keep what the guide already has.
            if ($names === []) {
                unset($fields['stops']);
            } else {
                $fields['stops'] = $names;
            }
        }

        $existing = $this->findExisting((string) $item->external_id, $payload);

        if ($existing !== null) {
            $changed = $this->describeChanges($existing, $fields);

            $existing->fill($fields)->save();

            return PublishResult::updated($existing, $changed);
        }

        $route = BusRoute::create($fields + [
            'position' => ((int) BusRoute::query()->max('position')) + 1,
            'is_active' => true,
        ]);

        return PublishResult::created(
            $route,
            'New '.$route->line_number.' line: '.$route->origin.' to '.$route->destination.'.',
        );
    }

    /**
     * `stops` is a list of names on the way, and `BusRoute::stopList()` reads the
     * same shape; anything that is not a plain string is dropped rather than
     * stored as a structure the guide cannot render.
     *
     * @return list<string>
     */
    private function stopNames(mixed $stops): array
    {
        if (! is_array($stops)) {
            return [];
        }

        $names = [];

        foreach ($stops as $stop) {
            if (is_array($stop)) {
                $stop = $stop['name'] ?? null;
            }

            $name = $this->clip($stop, 160);

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function describeChanges(BusRoute $route, array $fields): string
    {
        $bits = [];

        if (array_key_exists('fare', $fields) && (int) $route->fare !== (int) $fields['fare']) {
            $bits[] = 'fare '.($route->fare === null ? 'added' : $route->fare.' → '.$fields['fare']).' Kyats';
        }

        if (array_key_exists('service_start', $fields) && (string) $route->service_start !== (string) $fields['service_start']) {
            $bits[] = 'first bus now '.$fields['service_start'];
        }

        if (array_key_exists('stops', $fields) && $route->stopList() !== $fields['stops']) {
            $bits[] = count($fields['stops']).' stops listed';
        }

        return 'Updated line '.$route->line_number
            .($bits === [] ? ' (nothing the guide shows has changed).' : ': '.implode(', ', $bits).'.');
    }
}
