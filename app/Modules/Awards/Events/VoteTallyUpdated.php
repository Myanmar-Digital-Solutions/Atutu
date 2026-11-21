<?php

namespace App\Modules\Awards\Events;

use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Bookings\Events\Concerns\BroadcastsToEventLiveChannel;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A nominee's running total, pushed to the second screen while the vote is open.
 *
 * This is theatre rather than a record: the payload is a snapshot taken on a throttle,
 * and the only number that matters is the one the ledger adds up to afterwards. It is
 * also deliberately counts-only — no voter identities travel over a socket that
 * nominally anonymous fans are watching.
 */
class VoteTallyUpdated implements ShouldBroadcastNow
{
    use BroadcastsToEventLiveChannel, Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $tally
     */
    public function __construct(
        public AwardNominee $nominee,
        public array $tally,
        public int $editionEventId,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return $this->eventLiveChannels($this->editionEventId);
    }

    public function broadcastAs(): string
    {
        return 'awards.tally';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'awards.tally',
            'edition_event_id' => $this->editionEventId,
            'nominee_id' => (int) $this->nominee->id,
            'category_id' => (int) $this->nominee->award_category_id,
            'tally' => $this->tally,
            'updated_at' => now()->toIso8601String(),
        ];
    }
}
