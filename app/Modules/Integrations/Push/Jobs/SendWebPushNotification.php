<?php

namespace App\Modules\Integrations\Push\Jobs;

use App\Modules\Integrations\Push\Contracts\BrowserPushSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class SendWebPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    /**
     * @param  list<int>  $userIds
     * @param  array<string, string|int>  $data
     */
    public function __construct(
        public array $userIds,
        public string $title,
        public ?string $body = null,
        public array $data = [],
    ) {}

    public function handle(BrowserPushSender $push): void
    {
        try {
            $push->sendToUsers($this->userIds, $this->title, $this->body, $this->data);
        } catch (\Throwable $exception) {
            Log::warning('Web push notification failed.', [
                'recipients' => count($this->userIds),
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
