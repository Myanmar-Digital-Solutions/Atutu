<?php

namespace App\Modules\Security\Services;

use App\Modules\Security\Models\AuditLog;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuditLogger
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function log(
        string $action,
        ?User $actor = null,
        ?Model $subject = null,
        array $metadata = [],
    ): void {
        try {
            $request = request();

            AuditLog::create([
                'actor_id' => $actor?->getKey() ?? Auth::id(),
                'action' => $action,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
                'ip_address' => $request?->ip(),
                'user_agent' => Str::limit((string) $request?->userAgent(), 500),
                'request_id' => $request?->attributes->get('request_id'),
                'metadata' => $metadata === [] ? null : $this->redact($metadata),
            ]);
        } catch (\Throwable $exception) {
            // Auditing must never take down the request it is recording.
            Log::warning('Audit log write failed.', [
                'action' => $action,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function redact(array $metadata): array
    {
        foreach ($metadata as $key => $value) {
            if (is_array($value)) {
                $metadata[$key] = $this->redact($value);

                continue;
            }

            if (! is_string($value)) {
                continue;
            }

            if (in_array($key, ['phone', 'phone_number', 'to', 'from'], true)) {
                $metadata[$key] = self::maskPhone($value);
            } elseif (in_array($key, ['token', 'code', 'secret', 'password'], true)) {
                $metadata[$key] = '***';
            }
        }

        return $metadata;
    }

    public static function maskPhone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return $phone;
        }

        if (strlen($phone) <= 5) {
            return '***';
        }

        return substr($phone, 0, 4).'****'.substr($phone, -2);
    }
}
