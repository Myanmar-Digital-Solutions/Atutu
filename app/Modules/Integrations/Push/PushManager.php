<?php

namespace App\Modules\Integrations\Push;

use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Drivers\FcmPushSender;
use App\Modules\Integrations\Push\Drivers\LogPushSender;

class PushManager implements PushSender
{
    public function __construct(private readonly string $driver) {}

    public function send(array $tokens, string $title, string $body, array $data = []): void
    {
        $this->sender()->send($tokens, $title, $body, $data);
    }

    private function sender(): PushSender
    {
        return match ($this->driver) {
            'fcm' => new FcmPushSender,
            default => new LogPushSender,
        };
    }
}
