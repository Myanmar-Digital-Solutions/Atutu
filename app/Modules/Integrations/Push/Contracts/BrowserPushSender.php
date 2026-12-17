<?php

namespace App\Modules\Integrations\Push\Contracts;

interface BrowserPushSender
{
    /**
     * @param  list<int>  $userIds
     * @param  array<string, string|int>  $data
     */
    public function sendToUsers(array $userIds, string $title, ?string $body, array $data = []): void;
}
