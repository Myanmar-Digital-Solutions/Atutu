<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Contracts;

use App\Modules\Harvest\Models\HarvestSource;

/**
 * How the raw rows of a source are read.
 *
 * A connector knows a shape — Overpass elements, a MediaWiki API response, a
 * JSON feed with a path, a page of HTML, a file in the repo — and nothing else.
 * Which catalogue the rows are for is a normalizer's business, so a new feed of a
 * shape the platform already reads is configuration, not code.
 */
interface HarvestConnector
{
    public function kind(): string;

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(HarvestSource $source): array;
}
