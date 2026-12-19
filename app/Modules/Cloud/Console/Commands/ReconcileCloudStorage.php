<?php

namespace App\Modules\Cloud\Console\Commands;

use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudUsage;
use App\Modules\Cloud\Services\CloudMeterService;
use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Rebuild the cached readings from the rows that own the bytes.
 *
 * `cloud_usage` is a cache, and a cache that is never re-derived becomes the number
 * people argue with. This pass recomputes every member who holds anything, stamps the
 * allowance they are entitled to, and closes the trash window — the one place where a
 * discrepancy between the disk and the gauge is allowed to disappear.
 */
class ReconcileCloudStorage extends Command
{
    protected $signature = 'cloud:reconcile
                            {--user= : Only this member}
                            {--limit=500 : How many members to recount}
                            {--all : Include members who currently hold nothing}
                            {--no-trash : Leave expired trash bytes in place}';

    protected $description = 'Recount cloud usage from the files that own the bytes and close the trash window';

    public function handle(CloudQuotaService $quota, CloudMeterService $meter): int
    {
        if (! $quota->enabled()) {
            $this->warn('Cloud storage is switched off; the gauge is not being read.');
        }

        $ids = $this->members();

        if ($ids === []) {
            $this->info('Nothing to recount.');

            return self::SUCCESS;
        }

        $count = 0;
        $incomplete = 0;
        $bytes = 0;

        foreach ($ids as $userId) {
            $user = User::query()->find($userId);

            if ($user === null) {
                continue;
            }

            $usage = $meter->refresh($user, $quota->allowanceBytes($user));
            $count++;
            $bytes += (int) $usage->metered_bytes;

            if (! $usage->is_complete) {
                $incomplete++;
            }
        }

        $purged = $this->option('no-trash') ? 0 : $quota->purgeExpiredTrash();

        $this->info('Recounted '.$count.' member(s): '.number_format($bytes / (1024 * 1024), 1).' MB metered.');

        if ($incomplete > 0) {
            $this->warn($incomplete.' reading(s) exclude a source this deployment does not meter — the storage screen shows which.');
        }

        if ($purged > 0) {
            $this->info('Closed the trash window on '.$purged.' file(s).');
        }

        return self::SUCCESS;
    }

    /**
     * @return list<int>
     */
    private function members(): array
    {
        if ($this->option('user') !== null) {
            return [(int) $this->option('user')];
        }

        $limit = max(1, (int) $this->option('limit'));
        $ids = collect();

        if (Schema::hasTable('cloud_usage')) {
            $ids = $ids->merge(CloudUsage::query()->orderBy('user_id')->limit($limit)->pluck('user_id'));
        }

        if (Schema::hasTable('cloud_files')) {
            $ids = $ids->merge(
                CloudFile::query()->select('user_id')->distinct()->orderBy('user_id')->limit($limit)->pluck('user_id'),
            );
        }

        if ($this->option('all')) {
            $ids = $ids->merge(User::query()->orderBy('id')->limit($limit)->pluck('id'));
        }

        return $ids->map(fn ($id): int => (int) $id)->unique()->sort()->take($limit)->values()->all();
    }
}
