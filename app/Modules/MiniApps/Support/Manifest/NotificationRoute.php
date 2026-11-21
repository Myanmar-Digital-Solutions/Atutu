<?php

namespace App\Modules\MiniApps\Support\Manifest;

/**
 * Where a notification of a given type should take the member.
 *
 * Targets are written as `<app>.<link>` so one mini app can hand a notification
 * to another app's screen (a job application message opens the chat thread)
 * without either module importing the other.
 */
final class NotificationRoute
{
    /**
     * @param  list<string>  $params
     * @param  string  $type  the exact type, or the type prefix when $prefix is set
     */
    private function __construct(
        public readonly string $type,
        public readonly string $target,
        public readonly array $params = [],
        public readonly bool $prefix = false,
        public readonly ?string $requires = null,
    ) {}

    /**
     * @param  list<string>  $params
     */
    public static function for(string $type, string $target, array $params = []): self
    {
        return new self($type, $target, $params);
    }

    /**
     * @param  list<string>  $params
     */
    public static function prefixed(string $prefix, string $target, array $params = [], ?string $requires = null): self
    {
        return new self($prefix, $target, $params, true, $requires);
    }

    public function matches(string $type, array $data): bool
    {
        if ($this->requires !== null && ! array_key_exists($this->requires, $data)) {
            return false;
        }

        return $this->prefix ? str_starts_with($type, $this->type) : $type === $this->type;
    }

    /**
     * @return array{type: string, target: string, params: list<string>, prefix: bool, requires: string|null}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'target' => $this->target,
            'params' => $this->params,
            'prefix' => $this->prefix,
            'requires' => $this->requires,
        ];
    }
}
