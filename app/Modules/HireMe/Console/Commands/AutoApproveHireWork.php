<?php

namespace App\Modules\HireMe\Console\Commands;

use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Services\HireSettlementService;
use Illuminate\Console\Command;
use Throwable;

class AutoApproveHireWork extends Command
{
    protected $signature = 'hire:auto-approve';

    protected $description = 'Approve completed HireMe! work after the configured review window';

    public function handle(HireSettlementService $settlements): int
    {
        $hours = max(0, (int) config('atutu.hire_me.auto_approve_hours', 0));

        if ($hours === 0) {
            $this->info('HireMe! auto-approval is disabled.');

            return self::SUCCESS;
        }

        $approved = 0;
        $skipped = 0;
        $cutoff = now()->subHours($hours);

        HireJobSession::query()
            ->where('status', HireJobSession::STATUS_WORK_COMPLETED)
            ->whereNotNull('work_completed_at')
            ->where('work_completed_at', '<=', $cutoff)
            ->whereDoesntHave('invoices')
            ->orderBy('id')
            ->chunkById(100, function ($sessions) use ($settlements, &$approved, &$skipped): void {
                foreach ($sessions as $session) {
                    $serviceRequest = $session->request;

                    if ($serviceRequest === null || $serviceRequest->isTerminal()) {
                        $skipped++;

                        continue;
                    }

                    try {
                        $settlements->issueForSessions(null, $serviceRequest, [$session->id], true);
                        $approved++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $skipped++;
                    }
                }
            });

        $this->info("Auto-approved {$approved} HireMe! session(s), skipped {$skipped}.");

        return self::SUCCESS;
    }
}
