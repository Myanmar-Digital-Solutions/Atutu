<?php

namespace App\Modules\Integrations\Listeners;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Integrations\Webhooks\WebhookDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;

class DispatchWebhookForMessage implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(private readonly WebhookDispatcher $webhooks) {}

    public function handle(MessageSent $event): void
    {
        $this->webhooks->dispatch('message.created', [
            'message_id' => $event->message->id,
            'conversation_id' => $event->message->conversation_id,
            'sender_id' => $event->message->user_id,
            'body' => $event->message->body,
            'created_at' => optional($event->message->created_at)->toIso8601String(),
        ]);
    }
}
