<?php

namespace App\Modules\Awards\Events;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardResult;
use App\Modules\Bookings\Events\Concerns\BroadcastsToEventLiveChannel;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The envelope is open.
 *
 * Sent the instant an operator reveals one category, so everyone watching the stream
 * sees the same winner at the same moment instead of discovering it at different points
 * in a broadcast delay.
 */
class AwardRevealed implements ShouldBroadcastNow
{
    use BroadcastsToEventLiveChannel, Dispatchable, InteractsWithSockets;

    public function __construct(
        public AwardResult $result,
        public AwardCategory $category,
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
        return 'awards.revealed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'awards.revealed',
            'edition_event_id' => $this->editionEventId,
            'category' => [
                'id' => (int) $this->category->id,
                'slug' => $this->category->slug,
                'name' => $this->category->name,
                'name_myanmar' => $this->category->name_myanmar,
            ],
            'winner' => [
                'nominee_id' => (int) $this->result->award_nominee_id,
                'placement' => (int) $this->result->placement,
                'votes_total' => (int) $this->result->votes_total,
            ],
            'revealed_at' => optional($this->result->revealed_at ?? now())->toIso8601String(),
        ];
    }
}
