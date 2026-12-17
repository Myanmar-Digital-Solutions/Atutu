<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Connectors;

use App\Modules\Harvest\Contracts\HarvestConnector;
use App\Modules\Harvest\Models\HarvestSource;
use Illuminate\Support\Arr;
use RuntimeException;

/*
 * A file in this repository.
 *
 * Not everything arrives from the internet by itself. A fare table somebody typed,
 * a partner's export on a USB stick, a fixture card an operator edits the night
 * before — all of it is data the same queue should review, and keeping a local
 * source means the pipeline is testable without a network.
 *
 * Only a path inside the app directory is read, so a source row can never become
 * a way of asking the server for `/etc/passwd`.
 */
final class FileConnector implements HarvestConnector
{
    public function kind(): string
    {
        return HarvestSource::KIND_FILE;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(HarvestSource $source): array
    {
        $relative = trim((string) ($source->url !== null && $source->url !== '' ? $source->url : $source->query));

        if ($relative === '') {
            throw new RuntimeException('This file source names no path.');
        }

        $path = $this->inside(base_path(), $relative);

        if ($path === null || ! is_file($path)) {
            throw new RuntimeException("The file {$relative} is not there.");
        }

        $payload = json_decode((string) file_get_contents($path), true);

        if (! is_array($payload)) {
            throw new RuntimeException("{$relative} is not JSON.");
        }

        $rows = Arr::isList($payload) ? $payload : (array) data_get($payload, (string) data_get((array) $source->params, 'path', 'items'), []);
        $limit = max(1, $source->rowsPerRun());
        $clean = [];

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $row['_external_id'] = (string) ($row['id'] ?? $row['slug'] ?? $relative.'#'.(string) $index);
            $row['_source_url'] = 'file:'.$relative;

            $clean[] = $row;

            if (count($clean) >= $limit) {
                break;
            }
        }

        return $clean;
    }

    /**
     * @return null|string the real path, when it stays inside the app
     */
    private function inside(string $root, string $relative): ?string
    {
        $candidate = preg_match('#^([a-zA-Z]:[\\\\/]|[\\\\/])#', $relative) === 1
            ? $relative
            : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, ltrim($relative, '/\\'));

        $real = realpath($candidate);
        $base = realpath($root);

        if ($real === false || $base === false) {
            return null;
        }

        return str_starts_with($real, $base) ? $real : null;
    }
}
