<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Connectors;

use App\Modules\Harvest\Contracts\HarvestConnector;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Services\HarvestAi;
use App\Modules\Harvest\Support\HarvestHttp;
use Illuminate\Support\Str;
use RuntimeException;

/*
 * A page of HTML, read into rows.
 *
 * Most of what this platform would like to know is written for people, not for
 * machines: a hall's season page, a market's weekly price board, a promoter's
 * listing. The page is fetched, the markup is stripped to text, and the assistant
 * is asked to lay that text into the fields the target catalogue needs.
 *
 * This is the least certain connector, so it is the most wrapped: the page text
 * that was read is kept on the item, every row carries the page URL, and the
 * normalizer's confidence starts low so these are the rows an admin actually reads
 * before approving.
 */
final class HtmlConnector implements HarvestConnector
{
    public function __construct(
        private readonly HarvestHttp $http,
        private readonly HarvestAi $ai,
    ) {}

    public function kind(): string
    {
        return HarvestSource::KIND_HTML;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(HarvestSource $source): array
    {
        $url = trim((string) $source->url);

        if ($url === '') {
            throw new RuntimeException('This page source has no URL.');
        }

        $response = $this->http->get($url, $source->allowedHosts());

        if ($response->failed()) {
            throw new RuntimeException('The page answered with '.$response->status().'.');
        }

        $text = $this->textOf($response->body());

        if (Str::length($text) < 200) {
            throw new RuntimeException('The page has no readable text — it may need JavaScript.');
        }

        if (! $this->ai->available()) {
            throw new RuntimeException(
                'A page source needs the AI assistant to shape it. Enable a provider in Settings > Integrations > AI assistant.',
            );
        }

        $params = (array) $source->params;
        $schema = (array) ($params['schema'] ?? []);

        if ($schema === []) {
            throw new RuntimeException('This page source names no fields to extract.');
        }

        $rows = $this->ai->rows($text, $schema, (string) ($params['subject'] ?? $source->targetLabel()));

        $limit = max(1, $source->rowsPerRun());
        $clean = [];

        foreach (array_slice($rows, 0, $limit) as $index => $row) {
            $row['_source_url'] = $url;
            $row['_external_id'] = (string) ($row['id'] ?? $row['slug'] ?? Str::slug($url).'#'.(string) $index);
            $row['_page_text'] = Str::limit($text, 4000, '');
            $row['_extracted_by_ai'] = true;

            $clean[] = $row;
        }

        return $clean;
    }

    /**
     * Markup to readable text, with the parts nobody reads left out.
     */
    private function textOf(string $html): string
    {
        $html = (string) preg_replace(
            '#<(script|style|noscript|svg|form)\b[^>]*>.*?</\1>#is',
            ' ',
            $html,
        );

        $html = (string) preg_replace('#<(br|/p|/li|/h[1-6]|/tr)\b[^>]*>#i', "\n", $html);
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = preg_split('/\R+/', $text) ?: [];

        $lines = array_values(array_filter(
            array_map(static fn (string $line): string => trim(preg_replace('/\s+/u', ' ', $line) ?? $line), $lines),
            static fn (string $line): bool => $line !== '',
        ));

        return implode("\n", $lines);
    }
}
