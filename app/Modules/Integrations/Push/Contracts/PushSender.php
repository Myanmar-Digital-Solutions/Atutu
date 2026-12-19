<?php

namespace App\Modules\Integrations\Push\Contracts;

interface PushSender
{
    /**
     * @param  list<string>  $tokens
     * @param  array<string, string|int>  $data
     * @param  array<string, mixed>  $options  channel_id, tag, collapse_key, ttl (seconds),
     *                                         click_action, priority (high|normal),
     *                                         notification_priority, visibility
     */
    public function send(array $tokens, string $title, string $body, array $data = [], array $options = []): void;
}
