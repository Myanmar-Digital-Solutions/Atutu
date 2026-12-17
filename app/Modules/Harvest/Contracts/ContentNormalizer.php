<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Contracts;

use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestDraft;

/**
 * How a raw row becomes a proposal for one catalogue.
 *
 * Internet data arrives in whatever shape its publisher felt like that month, so
 * a normalizer reads aliases ("name" or "shop" or "operator"), drops what the
 * target table cannot hold, and scores how much of the row is actually usable.
 * Returning null is a normal answer: a row with nothing recognizable about it is
 * not a proposal, and queueing it would only teach an admin to click Approve
 * without reading.
 */
interface ContentNormalizer
{
    public function target(): string;

    /**
     * @param  array<string, mixed>  $row
     */
    public function normalize(array $row, HarvestSource $source): ?HarvestDraft;
}
