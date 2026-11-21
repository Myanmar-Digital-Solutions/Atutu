<?php

namespace App\Modules\Integrations\Listeners;

use App\Modules\Calls\Events\CallStarted;
use App\Modules\Integrations\Webhooks\WebhookDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;

class DispatchWebhookForCall implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(private readonly WebhookDispatcher $webhooks) {}

    public function handle(CallStarted $event): void
    {
        $this->webhooks->dispatch('call.started', [
            'call_id' => $event->call->id,
            'conversation_id' => $event->call->conversation_id,
            'type' => $event->call->type,
            'caller_id' => $event->call->caller_id,
            'callee_id' => $event->call->callee_id,
            'participant_ids' => $event->call->participantIds(),
            'created_at' => optional($event->call->created_at)->toIso8601String(),
        ]);
    }
}
