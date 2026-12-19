<?php

namespace App\Modules\Integrations\Push\Drivers;

use App\Modules\Integrations\Push\Contracts\PushSender;
use Illuminate\Support\Facades\Log;

class LogPushSender implements PushSender
{
    public function send(array $tokens, string $title, string $body, array $data = [], array $options = []): void
    {
        if ($tokens === []) {
            return;
        }

        Log::info('Push notification (log driver).', array_filter([
            'tokens' => count($tokens),
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'options' => $options === [] ? null : $options,
        ], fn ($value) => $value !== null));
    }
}
