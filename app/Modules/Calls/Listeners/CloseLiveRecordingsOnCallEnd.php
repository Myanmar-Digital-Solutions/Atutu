<?php

namespace App\Modules\Calls\Listeners;

use App\Modules\Calls\Events\CallEnded;
use App\Modules\Calls\Services\CallRecordingService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * Ends whatever capture was still running when the call itself ended.
 *
 * Neither CallController nor the expiry job knows recordings exist, so teardown is
 * reached through the event both of them already dispatch. The switch is checked
 * before anything queries, so while the platform has not opted in, ending a call
 * cannot grow a dependency on a table a checkout may not have created yet.
 *
 * After commit, because call teardown runs inside a database transaction: closing
 * earlier would tell everyone the capture stopped on a call end that then rolled back.
 */
class CloseLiveRecordingsOnCallEnd implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly CallRecordingService $recordings) {}

    public function handle(CallEnded $event): void
    {
        if (! $this->recordings->enabled()) {
            return;
        }

        $this->recordings->closeLiveOnCallEnd($event->call);
    }
}
