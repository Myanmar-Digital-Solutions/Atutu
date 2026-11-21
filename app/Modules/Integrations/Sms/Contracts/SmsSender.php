<?php

namespace App\Modules\Integrations\Sms\Contracts;

interface SmsSender
{
    public function send(string $phone, string $message): void;
}
