<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Console\Commands;

use App\Modules\GrabIT\Services\GrabEngine;
use Illuminate\Console\Command;

/*
 * Taking out what GrabIT was only ever borrowing.
 *
 * A finished file is a copy the member has not pulled to their device yet, not a
 * locker: after `grabit.retention_days` the bytes go and the row stays, so the history
 * still says what was downloaded. The same pass frees a download whose worker died —
 * a row stuck in `working` with no heartbeat is a claim on nothing — and deletes part
 * files no queue row points at any more, which is what a killed process leaves behind.
 */
class SweepGrabit extends Command
{
    protected $signature = 'grabit:sweep
        {--json : Print the sweep result as JSON.}';

    protected $description = 'Delete expired GrabIT copies and free downloads whose worker stopped';

    public function handle(GrabEngine $engine): int
    {
        $result = $engine->sweep();

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            'Freed %s from %d expired copy/copies; %d download(s) re-queued, %d stale paste(s), %d orphan part file(s) removed.',
            number_format((int) ($result['reclaimed_bytes'] ?? 0) / 1048576, 1).' MB',
            (int) ($result['purged'] ?? 0),
            (int) ($result['reset'] ?? 0),
            (int) ($result['links'] ?? 0),
            (int) ($result['parts'] ?? 0),
        ));

        return self::SUCCESS;
    }
}
