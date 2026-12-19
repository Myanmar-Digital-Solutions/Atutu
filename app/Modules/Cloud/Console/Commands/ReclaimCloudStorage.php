<?php

namespace App\Modules\Cloud\Console\Commands;

use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudSubscription;
use App\Modules\Cloud\Services\CloudFileService;
use App\Modules\Cloud\Support\CloudBytes;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The bytes a member who is gone can never come back for.
 *
 * Every other cloud pass works on a living locker, where the point is to make the owner
 * decide: a lock is a mark they can buy their way out of, and a trim is a nudge they can
 * see coming. A deleted account has no owner left to decide, so its files would sit on the
 * disk with no route to empty them — no pass reaches them, no trash can be emptied, and
 * the gauge that would show the overage belongs to nobody.
 *
 * This reports by default. `--purge` is the only thing that deletes: it leaves every row
 * behind as `purged`, so the record of what existed survives, and it never touches money.
 * A window a departed member paid for is refunded from the console by a named admin, which
 * is a decision this command has no business taking quietly.
 */
class ReclaimCloudStorage extends Command
{
    protected $signature = 'cloud:reclaim
                            {--days=30 : Only members whose account was deleted at least this many days ago}
                            {--limit=100 : How many members this pass may look at}
                            {--user= : Only this member, whatever its age}
                            {--purge : Delete the bytes; without it the pass only reports}';

    protected $description = 'Report or reclaim the locker bytes held by members whose accounts are gone';

    public function handle(CloudFileService $files, AuditLogger $audit): int
    {
        if (! Schema::hasTable('cloud_files')) {
            $this->warn('The locker is not set up here; nothing to reclaim.');

            return self::SUCCESS;
        }

        $members = $this->goneMembers();

        if ($members === []) {
            $this->info('No deleted account holds a locker.');

            return self::SUCCESS;
        }

        $purge = (bool) $this->option('purge');
        $purged = 0;
        $freed = 0;
        $folders = 0;
        $stuck = 0;
        $paid = 0;

        foreach ($members as $member) {
            $userId = (int) $member->id;
            $held = $this->holding($userId);
            $running = $this->runningWindows($userId);
            $paid += $running;

            if (! $purge) {
                $this->line(sprintf(
                    'member %d deleted %s: %s held, %d window(s) still paying',
                    $userId,
                    $member->deleted_at?->toDateString() ?? 'an unknown date',
                    $held['files'] === 0 ? 'nothing' : CloudBytes::format($held['bytes']),
                    $running,
                ));

                continue;
            }

            $user = User::withTrashed()->find($userId);

            if ($user === null) {
                continue;
            }

            $result = $files->reclaim($user);
            $purged += (int) $result['files'];
            $freed += (int) $result['bytes'];
            $folders += (int) $result['folders'];
            $stuck += (int) $result['stuck'];

            $audit->log('cloud.reclaimed', null, $user, $result + [
                'deleted_at' => $user->deleted_at?->toIso8601String(),
                'still_paid' => $running,
            ]);
        }

        if ($paid > 0) {
            $this->warn($paid.' window(s) are still paying for a member who is gone — refund them from the console.');
        }

        if (! $purge) {
            $this->info('Reported '.count($members).' member(s). Nothing was deleted; run with --purge to reclaim.');

            return self::SUCCESS;
        }

        $this->info('Reclaimed '.$purged.' file(s) ('.CloudBytes::format($freed).') and '.$folders.' folder(s) from '
            .count($members).' deleted account(s).');

        if ($stuck > 0) {
            // Their rows are untouched, so the next pass tries them again rather than the
            // operator being told a byte that is still on the disk came back.
            $this->warn($stuck.' file(s) the disk would not release; their rows are left for the next pass.');
        }

        return self::SUCCESS;
    }

    /**
     * Members whose account is gone, oldest first, so a pass that runs short leaves the
     * newest deletions alone rather than the oldest.
     *
     * @return list<object>
     */
    private function goneMembers(): array
    {
        $query = User::withTrashed()
            ->whereNotNull('deleted_at')
            ->orderBy('deleted_at')
            ->limit(max(1, (int) $this->option('limit')));

        if ($this->option('user') !== null) {
            $query->whereKey((int) $this->option('user'));
        } else {
            $query->where('deleted_at', '<=', now()->subDays(max(0, (int) $this->option('days'))));
        }

        return $query->get(['id', 'deleted_at'])->all();
    }

    /**
     * What the locker still counts, read the way the gauge reads it.
     *
     * @return array{files: int, bytes: int}
     */
    private function holding(int $userId): array
    {
        $row = CloudFile::query()
            ->where('user_id', $userId)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->selectRaw('count(*) as files, coalesce(sum(bytes), 0) as bytes')
            ->first();

        return ['files' => (int) ($row->files ?? 0), 'bytes' => (int) ($row->bytes ?? 0)];
    }

    private function runningWindows(int $userId): int
    {
        if (! Schema::hasTable('cloud_subscriptions')) {
            return 0;
        }

        return (int) CloudSubscription::query()->where('user_id', $userId)->current()->count();
    }
}