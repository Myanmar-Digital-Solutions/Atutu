<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Contracts;

use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Support\PublishResult;
use Illuminate\Database\Eloquent\Model;

/**
 * How an approved proposal is written into a catalogue.
 *
 * This is the only place the seven target tables are touched by the harvester, and
 * it runs after a decision, never instead of one. A publisher writes a whitelist of
 * fields and nothing else — an operator's featured flag, a creator's earnings, a
 * match's score are not the internet's to change, whatever a feed claims.
 */
interface ContentPublisher
{
    public function target(): string;

    /**
     * The catalogue row this proposal would change, or null when it is new.
     *
     * @param  array<string, mixed>  $payload
     */
    public function findExisting(string $externalId, array $payload): ?Model;

    public function publish(HarvestItem $item): PublishResult;
}
