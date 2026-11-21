<?php

namespace App\Modules\Jobs\Console\Commands;

use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\Jobs\Services\JobDiscoveryService;
use Illuminate\Console\Command;

class MaintainJobBoard extends Command
{
    protected $signature = 'jobs:maintain
        {--reminder-days= : Days before expiry to remind employers}
        {--skip-searches : Do not send the saved-search digests}
        {--json : Output the result as JSON}';

    protected $description = 'Clear lapsed featured boosts, remind employers about expiring postings and digest saved searches.';

    public function handle(JobBoardService $service, JobDiscoveryService $discovery): int
    {
        $days = $this->option('reminder-days');
        $days = $days === null ? $service->reminderDays() : max(1, (int) $days);

        $featured = $service->clearExpiredFeatures();
        $reminded = $service->sendExpiryReminders($days);
        $matched = $this->option('skip-searches') ? 0 : $discovery->notifySavedSearches();

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => true,
                'featured_cleared' => $featured,
                'reminded' => $reminded,
                'search_digests' => $matched,
            ]));
        } else {
            // The first sentence is what the board cron already logs; the
            // digest count is appended rather than rewritten into it.
            $this->info("Cleared {$featured} featured boost(s) and reminded {$reminded} employer(s). Saved-search digests: {$matched}.");
        }

        return self::SUCCESS;
    }
}
