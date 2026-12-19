<?php

namespace App\Modules\Bookings\Console\Commands;

use App\Modules\Bookings\Events\LiveStreamStateChanged;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Services\EventLiveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The live window is derived from timestamps, so nothing runs at the moment a
 * broadcast crosses into "live" or ends. This ticks the clock and publishes the
 * crossing to the event's live channel so a viewer already watching sees the
 * banner flip without re-reading the live endpoint.
 */
class PublishLiveTransitions extends Command
{
    protected $signature = 'bookings:live-transitions {--limit=200 : Maximum number of events to inspect}';

    protected $description = 'Broadcast live.stream state changes when a streamed event goes on air or ends';

    public function handle(EventLiveService $live): int
    {
        $now = now();
        $from = $now->copy()->subMinutes(2);

        $events = BookingEvent::query()
            ->whereNotNull('live_stream_url')
            ->where(function ($query) use ($from, $now): void {
                $query->whereBetween('live_starts_at', [$from, $now])
                    ->orWhereBetween('starts_at', [$from, $now])
                    ->orWhereBetween('live_ends_at', [$from, $now])
                    ->orWhereBetween('ends_at', [$from, $now]);
            })
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $published = 0;

        foreach ($events as $event) {
            if (! $event->hasLiveStream()) {
                continue;
            }

            $start = $event->live_starts_at ?? $event->starts_at;
            $end = $event->live_ends_at ?? $event->ends_at;

            foreach ([$start, $end] as $boundary) {
                if ($boundary === null || $boundary->lt($from) || $boundary->gt($now)) {
                    continue;
                }

                // The window slides over two minutes of ticks; the marker makes
                // each crossing publish exactly once no matter how many ticks see it.
                if (! Cache::add('bookings:live-transition:'.$event->id.':'.$boundary->timestamp, 1, now()->addDay())) {
                    continue;
                }

                event(new LiveStreamStateChanged(
                    $event,
                    $event->liveState($now),
                    $live->viewFor($event, null),
                ));

                $published++;
            }
        }

        $this->info("Published {$published} live state transition(s).");

        return self::SUCCESS;
    }
}
