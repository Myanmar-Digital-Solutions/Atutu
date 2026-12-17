<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Connectors;

use App\Modules\Harvest\Contracts\HarvestConnector;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestHttp;
use Illuminate\Support\Str;
use RuntimeException;

/*
 * Wikimedia Commons: the clip shelf.
 *
 * Shorts are the one target where the platform has to hold the file itself, since
 * a clip is served from Atutu's disk and re-hosting somebody's video is not
 * something a search result can authorize. Commons is different: every file there
 * carries a licence that says whether it may be copied and whose name has to be
 * shown with it. That licence travels with the row and an approval cannot lose it.
 *
 * Only video files inside the configured size cap are returned, and a file that
 * does not name a licence is dropped rather than guessed at.
 */
final class CommonsConnector implements HarvestConnector
{
    public function __construct(private readonly HarvestHttp $http) {}

    public function kind(): string
    {
        return HarvestSource::KIND_COMMONS;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(HarvestSource $source): array
    {
        $search = trim((string) ($source->query !== '' && $source->query !== null
            ? $source->query
            : data_get((array) $source->params, 'search', '')));

        if ($search === '') {
            throw new RuntimeException('This Commons source has no search.');
        }

        $maxBytes = (int) config('harvest.media.max_bytes', 26214400);

        $response = $this->http->get(
            (string) config('harvest.endpoints.commons'),
            $source->allowedHosts(),
            [
                'action' => 'query',
                'format' => 'json',
                'generator' => 'search',
                'gsrsearch' => 'filetype:video '.$search,
                'gsrnamespace' => '6',
                'gsrlimit' => (string) min(50, $source->rowsPerRun()),
                'prop' => 'imageinfo',
                'iiprop' => 'url|size|mime|extmetadata',
                'iiextmetadatafilter' => 'LicenseShortName|AttributionRequired|Artist|UsageTerm',
            ],
        );

        if ($response->failed()) {
            throw new RuntimeException('Commons answered with '.$response->status().'.');
        }

        $pages = (array) $response->json('query.pages', []);
        $rows = [];

        foreach ($pages as $page) {
            $info = (array) data_get($page, 'imageinfo.0');

            if ($info === [] || ! is_array($info)) {
                continue;
            }

            $mime = (string) ($info['mime'] ?? '');
            $size = (int) ($info['size'] ?? 0);

            if (! Str::startsWith($mime, 'video/') || $size <= 0 || $size > $maxBytes) {
                continue;
            }

            $meta = (array) ($info['extmetadata'] ?? []);
            $license = $this->metaValue($meta, 'LicenseShortName');

            // No licence on the file means no permission to copy it.
            if ($license === null || Str::lower($license) === 'unknown') {
                continue;
            }

            $rows[] = [
                '_external_id' => 'commons/'.Str::slug((string) ($page['title'] ?? $info['url'] ?? '')),
                '_name' => (string) $page['title'] ?? '',
                'title' => (string) ($page['title'] ?? ''),
                'descriptionurl' => (string) ($info['descriptionurl'] ?? ''),
                'url' => (string) ($info['url'] ?? ''),
                'thumburl' => (string) ($info['thumburl'] ?? ''),
                'mime' => $mime,
                'size' => $size,
                'width' => (int) ($info['width'] ?? 0),
                'height' => (int) ($info['height'] ?? 0),
                'license' => $license,
                'attribution_required' => Str::lower((string) $this->metaValue($meta, 'AttributionRequired')) === 'yes',
                'artist' => $this->metaValue($meta, 'Artist'),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function metaValue(array $meta, string $field): ?string
    {
        $value = data_get($meta, $field.'.value');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        // Commons metadata carries HTML markup around the value.
        $text = trim(strip_tags($value));

        return $text === '' ? null : Str::limit($text, 180, '');
    }
}
