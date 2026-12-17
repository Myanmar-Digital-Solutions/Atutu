<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Console\Commands;

use App\Modules\Harvest\Models\HarvestItem;
use Illuminate\Console\Command;

/*
 * Clearing out the proposals nobody took.
 *
 * A superseded or failed row has said its piece: the newer harvest replaced the
 * claim, or the publisher refused it and the reason is in `message`. Keeping those
 * forever only makes the queue's counts harder to read.
 *
 * An approved or rejected row is different — the audit log points at it, so the
 * sentence "why is this business listed as open on Sundays" is answered by the row
 * and its reviewer. Those are never deleted by this command, however old they get.
 */
class PruneHarvestHistory extends Command
{
    protected $signature = 'harvest:prune
        {--days= : How long to keep superseded and failed proposals (default: harvest.history_days).}';

    protected $description = 'Delete old superseded and failed harvest proposals; decisions are kept for the audit trail';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('harvest.history_days', 120)));
        $before = now()->subDays($days);

        $deleted = HarvestItem::query()
            ->whereIn('status', [HarvestItem::STATUS_SKIPPED, HarvestItem::STATUS_FAILED])
            ->where('created_at', '<', $before)
            ->delete();

        $this->components->info($deleted === 0
            ? 'No proposals older than '.$days.' days to clear.'
            : 'Cleared '.$deleted.' superseded or failed proposal(s) older than '.$days.' days.');

        return self::SUCCESS;
    }
}
