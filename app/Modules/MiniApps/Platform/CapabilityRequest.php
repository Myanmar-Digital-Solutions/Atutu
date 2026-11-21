<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * One mini app's request to another mini app.
 *
 * The payload is the caller's untrusted input, so handlers pull values through the
 * typed accessors here and every write endpoint runs the capability's schema
 * before the broker hands the request to the provider.
 */
final class CapabilityRequest
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $rules
     */
    private function __construct(
        public readonly string $capability,
        public readonly ?User $actor,
        public readonly ?string $consumerSlug,
        public readonly array $payload,
        public readonly ?string $requestId = null,
        public readonly ?string $idempotencyKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function make(
        string $capability,
        array $payload = [],
        ?User $actor = null,
        ?string $consumerSlug = null,
        ?string $requestId = null,
        ?string $idempotencyKey = null,
    ): self {
        return new self($capability, $actor, $consumerSlug, $payload, $requestId, $idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function validate(array $rules): array
    {
        return Validator::make($this->payload, $rules)->validate();
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->payload) && $this->payload[$key] !== null && $this->payload[$key] !== '';
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->payload[$key] ?? $default;
    }

    public function required(string $key): mixed
    {
        if (! $this->has($key)) {
            throw ValidationException::withMessages([$key => ['The '.$key.' field is required.']]);
        }

        return $this->payload[$key];
    }

    public function int(string $key, ?int $default = null): ?int
    {
        return $this->has($key) ? (int) $this->payload[$key] : $default;
    }

    public function string(string $key, ?string $default = null): ?string
    {
        return $this->has($key) ? trim((string) $this->payload[$key]) : $default;
    }

    /**
     * @return array<int, mixed>
     */
    public function array(string $key, array $default = []): array
    {
        $value = $this->input($key);

        if (is_array($value)) {
            return $value;
        }

        if ($value === null || $value === '') {
            return $default;
        }

        return [$value];
    }

    public function user(string $key): User
    {
        $id = (int) $this->required($key);
        $user = User::query()->find($id);

        if ($user === null) {
            throw ValidationException::withMessages([$key => ['The selected '.$key.' is invalid.']]);
        }

        return $user;
    }

    /**
     * A stable fingerprint of the call, used to spot a duplicate when no
     * explicit idempotency key was supplied.
     */
    public function fingerprint(): string
    {
        return sha1(json_encode([
            'capability' => $this->capability,
            'consumer' => $this->consumerSlug,
            'actor' => $this->actor?->id,
            'payload' => $this->payload,
        ]) ?: '');
    }
}
