<?php

namespace App\Modules\Cloud\Console\Commands;

use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Users\Models\User;
use Illuminate\Console\Command;

class EnforceCloudStorage extends Command
{
    protected $signature = 'cloud:enforce
                            {--user= : Only this member}
                            {--limit=200 : How many members to act on in this pass}
                            {--dry-run : Report the overage without locking or removing anything}';

    protected $description = 'Apply the over-allowance policy to members holding more space than they pay for';

    public function handle(CloudQuotaService $quota): int
    {
        if (! $quota->enabled()) {
            $this->warn('Cloud storage is switched off; nothing to enforce.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));

        $userIds = $this->option('user') !== null
            ? [(int) $this->option('user')]
            : $quota->overQuotaUserIds($limit);

        if ($userIds === []) {
            $this->info('No member is over allowance.');

            return self::SUCCESS;
        }

        $blocked = 0;
        $purged = 0;
        $freed = 0;

        foreach ($userIds as $userId) {
            $user = User::query()->find($userId);

            if ($user === null) {
                continue;
            }

            if ($dryRun) {
                $state = $quota->overview($user);
                $this->line(sprintf(
                    'user %d: %s used of %s (%s over, %s)',
                    $userId,
                    $this->mb($state['used_bytes']),
                    $this->mb($state['allowance_bytes']),
                    $this->mb($state['over_bytes']),
                    $state['policy'] === CloudQuotaService::POLICY_GRACE
                        ? 'grace '.($state['grace_days_left'] ?? 0).'d left'
                        : $state['policy'],
                ));

                if ($state['over']) {
                    $blocked++;
                }

                continue;
            }

            $result = $quota->applyPolicy($user);
            $purged += (int) ($result['purged'] ?? 0);
            $freed += (int) ($result['freed'] ?? 0);

            if ($result['blocked']) {
                $blocked++;
            }
        }

        $this->info($dryRun
            ? 'Dry run: '.$blocked.' member(s) over allowance under the '.$quota->policy().' policy.'
            : 'Writes blocked for '.$blocked.' member(s), purged '.$purged.' file(s) ('.$this->mb($freed).').');

        return self::SUCCESS;
    }

    private function mb(int $bytes): string
    {
        return number_format($bytes / (1024 * 1024), 1).' MB';
    }
}
