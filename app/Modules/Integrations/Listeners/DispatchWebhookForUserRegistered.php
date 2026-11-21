<?php

namespace App\Modules\Integrations\Listeners;

use App\Modules\Integrations\Webhooks\WebhookDispatcher;
use App\Modules\Users\Events\UserRegistered;
use Illuminate\Contracts\Queue\ShouldQueue;

class DispatchWebhookForUserRegistered implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(private readonly WebhookDispatcher $webhooks) {}

    public function handle(UserRegistered $event): void
    {
        $this->webhooks->dispatch('user.registered', [
            'user_id' => $event->user->id,
            'created_at' => optional($event->user->created_at)->toIso8601String(),
        ]);
    }
}
