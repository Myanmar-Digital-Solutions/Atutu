<?php

namespace App\Modules\Calls\Events;

use App\Modules\Calls\Events\Concerns\BroadcastsToCallParticipants;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallRecording;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CallRecordingStopped implements ShouldBroadcastNow
{
    use BroadcastsToCallParticipants, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Call $call,
        public CallRecording $recording,
        public ?int $stoppedBy = null,
        public string $reason = CallRecording::STOPPED_BY_RECORDER,
    ) {
        $this->call->loadMissing(['caller', 'callee', 'participants']);
        $this->recording->loadMissing('recorder');
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->callChannels($this->call);
    }

    public function broadcastAs(): string
    {
        return 'call.recording.stopped';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'call.recording.stopped',
            'call_id' => $this->call->id,
            'recording' => [
                'id' => $this->recording->id,
                'status' => $this->recording->status,
                'media' => $this->recording->media,
                'recorder_id' => $this->recording->recorder_id,
                'stopped_by' => $this->stoppedBy,
                'stop_reason' => $this->reason,
                'stopped_at' => $this->recording->stopped_at?->toIso8601String(),
            ],
        ];
    }
}
