<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use Illuminate\Support\Str;

class HireTimeline
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function record(
        HireServiceRequest $serviceRequest,
        ?User $actor,
        string $type,
        ?string $message = null,
        array $data = [],
        ?HireJobSession $session = null,
        ?float $latitude = null,
        ?float $longitude = null,
    ): HireRequestEvent {
        return HireRequestEvent::query()->create([
            'service_request_id' => $serviceRequest->id,
            'session_id' => $session?->id,
            'actor_id' => $actor?->id,
            'type' => $type,
            'message' => $message === null ? null : mb_substr($message, 0, 255),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'correlation_id' => (string) Str::ulid(),
            'ip_address' => request()?->ip(),
            'data' => $data === [] ? null : $data,
        ]);
    }
}
