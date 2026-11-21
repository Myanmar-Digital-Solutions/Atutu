<?php

namespace App\Modules\Integrations\Push\Jobs;

use App\Modules\Integrations\Push\Contracts\PushSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    /**
     * @param  list<string>  $tokens
     * @param  array<string, string|int>  $data
     */
    public function __construct(
        public array $tokens,
        public string $title,
        public string $body,
        public array $data = [],
    ) {}

    public function handle(PushSender $push): void
    {
        try {
            $push->send($this->tokens, $this->title, $this->body, $this->data);
        } catch (\Throwable $exception) {
            Log::warning('Business push notification failed.', [
                'tokens' => count($this->tokens),
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
