<?php

namespace App\Modules\Integrations\Sms\Drivers;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Security\Services\AuditLogger;
use Illuminate\Support\Facades\Log;

class LogSmsSender implements SmsSender
{
    public function send(string $phone, string $message): void
    {
        Log::info('SMS dispatched (log driver).', [
            'phone' => AuditLogger::maskPhone($phone),
            'length' => strlen($message),
        ]);

        if (app()->environment('local', 'testing')) {
            @file_put_contents(
                storage_path('logs/sms.log'),
                sprintf("[%s] %s: %s\n", now()->toDateTimeString(), $phone, $message),
                FILE_APPEND
            );
        }
    }
}
