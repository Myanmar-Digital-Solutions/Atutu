<?php

namespace App\Modules\Integrations\Push\Contracts;

interface PushSender
{
    /**
     * @param  list<string>  $tokens
     * @param  array<string, string|int>  $data
     */
    public function send(array $tokens, string $title, string $body, array $data = []): void;
}
