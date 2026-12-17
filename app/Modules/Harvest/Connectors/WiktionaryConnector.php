<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Connectors;

use App\Modules\Harvest\Contracts\HarvestConnector;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestHttp;
use Illuminate\Support\Str;
use RuntimeException;

/*
 * Wiktionary, through the MediaWiki API.
 *
 * The dictionary needs English senses at scale, and Wiktionary is one of the few
 * places that text is free to reuse (CC BY-SA, so the entry records the licence and
 * links back). A page title list is the source query; the API returns plain-text
 * extracts, which is what the normalizer then shapes into a Myanmar gloss.
 *
 * Fifty titles is the API's own batch ceiling, so the list is chunked instead of
 * sending one request per word — a word at a time is ten thousand requests a day.
 */
final class WiktionaryConnector implements HarvestConnector
{
    private const BATCH = 50;

    public function __construct(private readonly HarvestHttp $http) {}

    public function kind(): string
    {
        return HarvestSource::KIND_WIKTIONARY;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(HarvestSource $source): array
    {
        $titles = $this->titles($source);

        if ($titles === []) {
            throw new RuntimeException('This Wiktionary source lists no words to read.');
        }

        $endpoint = (string) config('harvest.endpoints.wiktionary');
        $hosts = $source->allowedHosts();
        $rows = [];

        foreach (array_chunk($titles, self::BATCH) as $chunk) {
            $response = $this->http->get($endpoint, $hosts, [
                'action' => 'query',
                'format' => 'json',
                'prop' => 'extracts|info',
                'explaintext' => '1',
                'exsectionformat' => 'plain',
                'redirects' => '1',
                'inprop' => 'url',
                'titles' => implode('|', $chunk),
            ]);

            if ($response->failed()) {
                throw new RuntimeException('Wiktionary answered with '.$response->status().'.');
            }

            $pages = (array) $response->json('query.pages', []);

            foreach ($pages as $page) {
                if (! is_array($page) || isset($page['missing'])) {
                    continue;
                }

                $title = (string) ($page['title'] ?? '');

                if ($title === '') {
                    continue;
                }

                $rows[] = [
                    '_external_id' => 'wiktionary/'.Str::slug($title),
                    '_name' => $title,
                    'word' => $title,
                    'extract' => (string) ($page['extract'] ?? ''),
                    'canonical_url' => (string) ($page['fullurl'] ?? ''),
                ];
            }
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function titles(HarvestSource $source): array
    {
        $limit = max(1, $source->rowsPerRun());

        $fromParams = array_filter(array_map(
            static fn (mixed $title): string => trim((string) $title),
            (array) data_get((array) $source->params, 'titles', []),
        ));

        $words = $fromParams !== []
            ? $fromParams
            : array_filter(array_map('trim', preg_split('/[\n,;]+/', (string) $source->query) ?: []));

        return array_slice(array_values($words), 0, $limit);
    }
}
