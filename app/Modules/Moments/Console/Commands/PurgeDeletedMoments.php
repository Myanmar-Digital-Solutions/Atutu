<?php

namespace App\Modules\Moments\Console\Commands;

use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Support\MomentMedia;
use Illuminate\Console\Command;

class PurgeDeletedMoments extends Command
{
    protected $signature = 'moments:purge-deleted {--grace-days=30 : Days to keep removed moments before permanent deletion}';

    protected $description = 'Permanently delete removed moments and their media after the grace period';

    public function handle(MomentMedia $media): int
    {
        $graceDays = max(1, (int) $this->option('grace-days'));
        $cutoff = now()->subDays($graceDays);
        $purged = 0;

        Moment::onlyTrashed()
            ->where('deleted_at', '<', $cutoff)
            ->with('media')
            ->chunkById(200, function ($moments) use (&$purged, $media): void {
                foreach ($moments as $moment) {
                    foreach ($moment->media as $attachment) {
                        $media->delete($attachment->path);
                    }

                    $moment->forceDelete();
                    $purged++;
                }
            });

        $this->info("Purged {$purged} removed moment(s) past the grace period.");

        return self::SUCCESS;
    }
}
