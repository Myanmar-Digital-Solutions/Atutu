<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Connectors;

use App\Modules\Harvest\Contracts\HarvestConnector;
use App\Modules\Harvest\Models\HarvestSource;
use RuntimeException;

/**
 * Which reader handles which kind of source.
 *
 * A source row chooses one of these by `kind`, and nothing else decides how the
 * fetch happens — that stays a per-connector question so registering a feed of a
 * shape already read here is configuration.
 */
final class ConnectorRegistry
{
    private const CONNECTORS = [
        HarvestSource::KIND_OVERPASS => OverpassConnector::class,
        HarvestSource::KIND_WIKTIONARY => WiktionaryConnector::class,
        HarvestSource::KIND_COMMONS => CommonsConnector::class,
        HarvestSource::KIND_JSON => JsonConnector::class,
        HarvestSource::KIND_HTML => HtmlConnector::class,
        HarvestSource::KIND_FILE => FileConnector::class,
    ];

    public function for(HarvestSource $source): HarvestConnector
    {
        $class = self::CONNECTORS[(string) $source->kind] ?? null;

        if ($class === null) {
            throw new RuntimeException("Unknown harvest source kind [{$source->kind}].");
        }

        return app($class);
    }

    /**
     * @return array<string, string> kind => label
     */
    public static function options(): array
    {
        return [
            HarvestSource::KIND_OVERPASS => 'OpenStreetMap (Overpass)',
            HarvestSource::KIND_JSON => 'JSON feed',
            HarvestSource::KIND_HTML => 'Web page (AI-shaped)',
            HarvestSource::KIND_WIKTIONARY => 'Wiktionary',
            HarvestSource::KIND_COMMONS => 'Wikimedia Commons video',
            HarvestSource::KIND_FILE => 'Local file',
        ];
    }
}
