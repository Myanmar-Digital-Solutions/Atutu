<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Services;

use App\Modules\Harvest\Connectors\ConnectorRegistry;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestDraft;
use App\Modules\Harvest\Support\HarvestFingerprint;
use App\Modules\Harvest\Support\HarvestRun;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/*
 * Reading a source and turning what it says into proposals.
 *
 * Three things happen here and nothing else: the connector fetches, the normalizer
 * decides whether the row is worth proposing, and the policy decides who has to say
 * yes. Writing to a catalogue table is never in this class — the only way content
 * gets published is through `HarvestReviewer`, whether the click came from an admin
 * or from the line below.
 *
 * The dedupe is what makes an hourly run safe to leave running: a row the source
 * already offered with the same fields is not offered again, and a row whose fields
 * moved supersedes the proposal that was waiting about it. Re-running a feed twice
 * in a minute must not produce two identical review items.
 */
final class HarvestRunner
{
    public function __construct(
        private readonly ConnectorRegistry $connectors,
        private readonly HarvestAi $ai,
        private readonly HarvestReviewer $reviewer,
    ) {}

    public function run(HarvestSource $source, bool $dryRun = false, ?User $actor = null): HarvestRun
    {
        $origin = HarvestTargets::label((string) $source->target).'@'.$source->kind
           .(filled($source->url) ? ':'.$source->url : '');

        if (! (bool) config('harvest.harvesting_enabled', true)) {
            return HarvestRun::failed($source, 'Harvesting is switched off (harvest.harvesting_enabled).', $origin);
        }

        if (! HarvestTargets::isEnabled((string) $source->target)) {
            return HarvestRun::failed($source, 'The '.HarvestTargets::label((string) $source->target).' target is switched off.', $origin);
        }

        $this->ai->beginRun();

        try {
            $rows = $this->connectors->for($source)->rows($source);
        } catch (Throwable $exception) {
            $source->recordRun(HarvestSource::RUN_FAILED, [], $exception->getMessage());

            return HarvestRun::failed($source, $exception->getMessage(), $origin);
        }

        $normalizer = HarvestTargets::normalizer((string) $source->target);
        $publisher = HarvestTargets::publisher((string) $source->target);
        $counts = ['fetched' => count($rows), 'queued' => 0, 'published' => 0,
            'unchanged' => 0, 'ignored' => 0, 'unreadable' => 0, 'failed' => 0];

        foreach (array_slice($rows, 0, $source->rowsPerRun()) as $row) {
            try {
                $draft = is_array($row) ? $normalizer->normalize($row, $source) : null;
            } catch (Throwable $exception) {
                $counts['failed']++;

                continue;
            }

            if ($draft === null) {
                $counts['unreadable']++;

                continue;
            }

            $fingerprint = HarvestFingerprint::of($draft->fields);

            // The unique index on (source, external id, fingerprint) is what this
            // question is really asking: has this exact claim been offered before?
            if (HarvestItem::query()
                ->where('harvest_source_id', $source->id)
                ->where('external_id', $draft->externalId)
                ->where('fingerprint', $fingerprint)
                ->exists()
            ) {
                $counts['unchanged']++;

                continue;
            }

            $existing = $publisher->findExisting($draft->externalId, $draft->fields);
            $isUpdate = $existing !== null;

            if ($isUpdate && (string) $source->on_change === HarvestSource::ON_CHANGE_IGNORE) {
                $counts['ignored']++;

                continue;
            }

            if ($dryRun) {
                $counts['queued']++;

                continue;
            }

            $item = $this->propose($source, $draft, $fingerprint, $isUpdate, (int) ($existing?->id ?? 0));

            // A trusted feed may move something it already published; a brand-new
            // record always needs a person unless the source says otherwise.
            $autoPublish = ! $source->review_required
                || ($isUpdate && (string) $source->on_change === HarvestSource::ON_CHANGE_AUTO);

            if (! $autoPublish) {
                $counts['queued']++;

                continue;
            }

            try {
                $this->reviewer->approve($item, $actor);
                $counts['published']++;
            } catch (Throwable $exception) {
                $item->forceFill([
                    'status' => HarvestItem::STATUS_FAILED,
                    'message' => $exception->getMessage(),
                ])->save();
                $counts['failed']++;
            }
        }

        $run = HarvestRun::completed($source, $counts, $origin, $dryRun);
        $source->recordRun($run->status, $counts, $run->error);

        return $run;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function propose(
        HarvestSource $source,
        HarvestDraft $draft,
        string $fingerprint,
        bool $isUpdate,
        int $existingId,
    ): HarvestItem {
        return DB::transaction(function () use ($source, $draft, $fingerprint, $isUpdate, $existingId): HarvestItem {
            // Whatever was waiting about this same thing is now out of date.
            HarvestItem::query()
                ->where('harvest_source_id', $source->id)
                ->where('external_id', $draft->externalId)
                ->where('status', HarvestItem::STATUS_PENDING)
                ->where('fingerprint', '!=', $fingerprint)
                ->each(fn (HarvestItem $item) => $item->supersede('A newer harvest of the same thing replaced it.'));

            return HarvestItem::create([
                'harvest_source_id' => $source->id,
                'target' => (string) $source->target,
                'external_id' => $draft->externalId,
                'fingerprint' => $fingerprint,
                'action' => $isUpdate ? HarvestItem::ACTION_UPDATE : HarvestItem::ACTION_CREATE,
                'existing_id' => $existingId ?: null,
                'title' => $draft->title,
                'summary' => $draft->summary,
                'payload' => $draft->filledFields(),
                'raw' => $draft->raw,
                'source_url' => $draft->sourceUrl,
                'license' => $draft->license,
                'attribution' => $draft->attribution,
                'confidence' => $draft->confidence,
                'status' => HarvestItem::STATUS_PENDING,
            ]);
        });
    }
}
