<?php

namespace App\Modules\Shared\Http\Concerns;

use Illuminate\Support\Facades\Log;

trait BroadcastsSafely
{
    /**
     * A realtime outage must never fail a write that was already persisted.
     */
    protected function broadcastSafely(object $event): void
    {
        try {
            broadcast($event);
        } catch (\Throwable $exception) {
            Log::warning('Realtime broadcast failed.', [
                'event' => $event::class,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
