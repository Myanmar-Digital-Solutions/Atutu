<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Connectors;

use App\Modules\Harvest\Contracts\HarvestConnector;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestHttp;
use Illuminate\Support\Arr;
use RuntimeException;

/*
 * Any JSON feed an operator names.
 *
 * This is the source type that makes the platform self-sufficient: a partner who
 * publishes fares, fixtures, prices or events as JSON is registered in the admin
 * console by URL and the dot path to the list, and it is read the next time the
 * scheduler runs. No code changes hands.
 *
 * `params.path` points at the array (default: the payload itself, or its first
 * list-valued key), and `params.id` names the field the feed uses to identify a
 * row so a re-run recognises it instead of proposing a duplicate.
 */
final class JsonConnector implements HarvestConnector
{
    public function __construct(private readonly HarvestHttp $http) {}

    public function kind(): string
    {
        return HarvestSource::KIND_JSON;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(HarvestSource $source): array
    {
        $url = trim((string) $source->url);

        if ($url === '') {
            throw new RuntimeException('This JSON source has no URL.');
        }

        $params = (array) $source->params;
        $response = $this->http->get($url, $source->allowedHosts(), (array) ($params['query'] ?? []));

        if ($response->failed()) {
            throw new RuntimeException('The feed answered with '.$response->status().'.');
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new RuntimeException('The feed is not JSON.');
        }

        $rows = $this->rowsFrom($payload, (string) ($params['path'] ?? ''));
        $idField = (string) ($params['id'] ?? 'id');
        $limit = max(1, $source->rowsPerRun());
        $clean = [];

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $row['_external_id'] = (string) ($row[$idField] ?? $row['slug'] ?? $row['key'] ?? $url.'#'.$index);
            $row['_source_url'] = (string) ($row['url'] ?? $row['link'] ?? $url);

            $clean[] = $row;

            if (count($clean) >= $limit) {
                break;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $payload
     * @return list<mixed>
     */
    private function rowsFrom(array $payload, string $path): array
    {
        if ($path !== '') {
            $found = data_get($payload, $path);

            return is_array($found) ? array_values($found) : [];
        }

        // A bare list is already the rows; an envelope is usually one key deep.
        if (Arr::isList($payload)) {
            return $payload;
        }

        foreach (['data', 'items', 'results', 'rows', 'entries', 'fixtures', 'events'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key]) && Arr::isList($payload[$key])) {
                return $payload[$key];
            }
        }

        // A single-object feed is still one row of content.
        throw new RuntimeException('The feed has no list of rows to read.');
    }
}
