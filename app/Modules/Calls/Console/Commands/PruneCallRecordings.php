<?php

namespace App\Modules\Calls\Console\Commands;

use App\Modules\Calls\Services\CallRecordingService;
use Illuminate\Console\Command;

/**
 * Retention for call recordings: closes captures whose device never came back with a
 * file, then deletes the bytes of recordings past their window. The rows survive as
 * `expired` — deleting them would erase the fact that a person was recorded.
 */
class PruneCallRecordings extends Command
{
    protected $signature = 'calls:prune-recordings';

    protected $description = 'Close un-uploaded call recordings and delete those past their retention window';

    public function handle(CallRecordingService $recordings): int
    {
        $closed = $recordings->closeStaleUploads();
        $purged = $recordings->purgeExpired();

        $this->info("Closed {$closed} un-uploaded recording(s), purged {$purged} past retention.");

        return self::SUCCESS;
    }
}
