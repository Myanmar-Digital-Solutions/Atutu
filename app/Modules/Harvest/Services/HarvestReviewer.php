<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Services;

use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Harvest\Support\PublishResult;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/*
 * The moment a proposal becomes catalogue content.
 *
 * Approval is the only write path the harvester has into the seven target tables,
 * and it is reached in two ways: an admin clicking Approve, and a source trusted
 * enough to apply its own changes. Both come through here, so the audit trail and
 * the "what did this write" note are recorded the same way whichever it was — an
 * automatic publish with nobody watching is exactly the case that has to be
 * reconstructable later.
 *
 * A publisher that refuses (no region, no curator account, a clip over the cap)
 * leaves the proposal behind as `failed` with its sentence attached. The row stays
 * in the queue so the operator can fix the configuration and approve it again
 * instead of waiting a day for the feed to come round.
 */
final class HarvestReviewer
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function approve(HarvestItem $item, ?User $actor = null): PublishResult
    {
        if ((string) $item->status === HarvestItem::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'item' => 'This proposal has already been approved.',
            ]);
        }

        if ((string) $item->status === HarvestItem::STATUS_REJECTED) {
            throw ValidationException::withMessages([
                'item' => 'This proposal was already rejected.',
            ]);
        }

        $result = HarvestTargets::publisher((string) $item->target)->publish($item);

        $item->forceFill([
            'status' => HarvestItem::STATUS_APPROVED,
            'action' => $result->wasSkipped() ? (string) $item->action : $result->action,
            'auditable_type' => $result->subject->getMorphClass(),
            'auditable_id' => $result->subject->getKey(),
            'reviewed_by' => $actor?->id,
            'reviewed_at' => now(),
            'rejection_reason' => null,
            'message' => $result->describe(),
        ])->save();

        $this->audit->log($actor === null ? 'admin.harvest_auto_published' : 'admin.harvest_approved', $actor, $item, [
            'target' => (string) $item->target,
            'source' => (string) $item->source?->name,
            'external_id' => (string) $item->external_id,
            'title' => (string) $item->title,
            'written' => $result->wasSkipped() ? null : $result->subject->getMorphClass().'#'.$result->subject->getKey(),
            'note' => $result->describe(),
        ]);

        return $result;
    }

    public function reject(HarvestItem $item, ?User $actor, string $reason): HarvestItem
    {
        if ((string) $item->status === HarvestItem::STATUS_APPROVED) {
            // The catalogue row is already live and members may be looking at it.
            // Taking it back down is a decision in that module, not a redo of this one.
            throw ValidationException::withMessages([
                'item' => 'This proposal is already published; retire it from its own module instead.',
            ]);
        }

        $item->forceFill([
            'status' => HarvestItem::STATUS_REJECTED,
            'reviewed_by' => $actor?->id,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
        ])->save();

        $this->audit->log('admin.harvest_rejected', $actor, $item, [
            'target' => (string) $item->target,
            'source' => (string) $item->source?->name,
            'title' => (string) $item->title,
            'reason' => $reason,
        ]);

        return $item;
    }

    /**
     * Approving a page of proposals one at a time, because a batch that stops at
     * the first row that does not fit leaves the admin thinking the rest went in.
     *
     * @param  Collection<int, HarvestItem>  $items
     * @return array{approved: int, failed: list<string>}
     */
    public function approveMany(Collection $items, ?User $actor = null): array
    {
        $approved = 0;
        $failed = [];

        foreach ($items as $item) {
            try {
                $this->approve($item, $actor);
                $approved++;
            } catch (ValidationException $exception) {
                $failed[] = $item->title.': '.implode(' ', $exception->errors()['item'] ?? []);
            } catch (\Throwable $exception) {
                $failed[] = $item->title.': '.$exception->getMessage();
            }
        }

        return ['approved' => $approved, 'failed' => $failed];
    }
}
