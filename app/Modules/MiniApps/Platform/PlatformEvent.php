<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A fact one mini app tells the rest of the platform, e.g. `shop.order.paid`.
 *
 * Publishing a fact instead of calling a sibling's service is what keeps the apps
 * independently deployable inside one Laravel process.
 */
final class PlatformEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    private function __construct(
        public readonly string $name,
        public readonly array $payload,
        public readonly string $id,
        public readonly ?int $actorId,
        public readonly ?string $sourceApp,
        public readonly Carbon $occurredAt,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function make(string $name, array $payload = [], ?User $actor = null, ?string $sourceApp = null): self
    {
        return new self(
            $name,
            $payload,
            'mae_'.Str::ulid(),
            $actor?->id,
            $sourceApp,
            Carbon::now(),
        );
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->payload[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'payload' => $this->payload,
            'actor_id' => $this->actorId,
            'source_app' => $this->sourceApp,
            'occurred_at' => $this->occurredAt->toIso8601String(),
        ];
    }
}
