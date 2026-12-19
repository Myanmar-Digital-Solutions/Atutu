<?php

namespace App\Modules\Integrations\Push;

use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Drivers\FcmPushSender;
use App\Modules\Integrations\Push\Drivers\LogPushSender;

class PushManager implements PushSender
{
    private ?PushSender $sender = null;

    private string $fingerprint = '';

    public function __construct(private readonly string $driver) {}

    public function send(array $tokens, string $title, string $body, array $data = [], array $options = []): void
    {
        $this->sender()->send($tokens, $title, $body, $data, $options);
    }

    public function driverName(): string
    {
        return $this->driver;
    }

    /**
     * FcmPushSender keeps its OAuth token on the instance, so rebuilding it per
     * send would re-run the token exchange for every batch. The cached driver is
     * dropped as soon as the service account it was built from no longer matches,
     * which is what lets Settings > Integrations rotate credentials live.
     */
    private function sender(): PushSender
    {
        $fingerprint = $this->driver.':'.md5(json_encode([
            config('services.push.fcm.credentials_json'),
            config('services.push.fcm.credentials_path'),
        ]));

        if ($this->sender !== null && $this->fingerprint === $fingerprint) {
            return $this->sender;
        }

        $this->fingerprint = $fingerprint;

        return $this->sender = match ($this->driver) {
            'fcm' => new FcmPushSender,
            default => new LogPushSender,
        };
    }
}
