<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class HireEventLogger
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function record(
        HireServiceRequest $request,
        ?User $actor,
        string $type,
        ?string $message = null,
        array $data = [],
        ?HireJobSession $session = null,
        ?float $latitude = null,
        ?float $longitude = null,
    ): HireRequestEvent {
        $httpRequest = request();
        $correlationId = $httpRequest instanceof Request ? (string) $httpRequest->header('Idempotency-Key', '') : '';

        if ($correlationId === '' || mb_strlen($correlationId) > 26) {
            $correlationId = (string) Str::ulid();
        }

        return HireRequestEvent::query()->create([
            'service_request_id' => $request->id,
            'session_id' => $session?->id,
            'actor_id' => $actor?->id,
            'type' => $type,
            'message' => $message === null ? null : mb_substr($message, 0, 255),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'correlation_id' => $correlationId,
            'ip_address' => $httpRequest instanceof Request ? $httpRequest->ip() : null,
            'data' => $data === [] ? null : $data,
        ]);
    }
}
