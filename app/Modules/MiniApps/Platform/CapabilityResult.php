<?php

namespace App\Modules\MiniApps\Platform;

/**
 * What a mini app says back when another mini app calls it.
 */
final class CapabilityResult
{
    public const SUCCEEDED = 'succeeded';

    public const DUPLICATE = 'duplicate';

    public const DENIED = 'denied';

    public const FAILED = 'failed';

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function __construct(
        public readonly string $status,
        public readonly string $message,
        public readonly array $data = [],
        public readonly int $httpStatus = 200,
        public readonly ?string $error = null,
        public readonly array $context = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function ok(array $data = [], string $message = 'Capability completed.', int $statusCode = 200): self
    {
        return new self(self::SUCCEEDED, $message, $data, $statusCode);
    }

    /**
     * The call was replayed; the original result is returned untouched.
     *
     * @param  array<string, mixed>  $data
     */
    public static function replayed(array $data, string $message = 'Duplicate request replayed.'): self
    {
        return new self(self::DUPLICATE, $message, $data);
    }

    public static function denied(string $reason, int $statusCode = 403): self
    {
        return new self(self::DENIED, $reason, httpStatus: $statusCode, error: $reason);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function failed(string $reason, int $statusCode = 422, array $context = []): self
    {
        return new self(self::FAILED, $reason, httpStatus: $statusCode, error: $reason, context: $context);
    }

    public function succeeded(): bool
    {
        return $this->status === self::SUCCEEDED || $this->status === self::DUPLICATE;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'message' => $this->message,
            'data' => $this->data,
        ];
    }
}
