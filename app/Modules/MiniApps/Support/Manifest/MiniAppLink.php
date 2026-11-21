<?php

namespace App\Modules\MiniApps\Support\Manifest;

/**
 * One named destination inside a mini app.
 *
 * The screen string is what the member client already routes on; the params list
 * is the whitelist the server will forward, so no client invents its own link
 * shape and a notification can never smuggle an unexpected key.
 */
final class MiniAppLink
{
    /**
     * @param  list<string>  $params
     * @param  array<string, mixed>  $defaults  params the link always carries
     */
    private function __construct(
        public readonly string $key,
        public readonly string $screen,
        public readonly array $params = [],
        public readonly string $label = '',
        public readonly array $defaults = [],
    ) {}

    /**
     * @param  list<string>  $params
     * @param  array<string, mixed>  $defaults
     */
    public static function make(string $key, string $screen, array $params = [], string $label = '', array $defaults = []): self
    {
        return new self($key, $screen, $params, $label !== '' ? $label : ucwords(str_replace('-', ' ', $key)), $defaults);
    }

    /**
     * Keep only the declared params, in declared order, then apply the constants
     * this link always travels with.
     *
     * A caller may pass a narrower whitelist, which is how a notification declares
     * exactly the keys its own payload carries without re-declaring the screen.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>|null  $only
     * @return array<string, mixed>
     */
    public function filterParams(array $values, ?array $only = null): array
    {
        $params = [];

        foreach ($only ?? $this->params as $key) {
            if (array_key_exists($key, $values) && $values[$key] !== null) {
                $params[$key] = $values[$key];
            }
        }

        foreach ($this->defaults as $key => $value) {
            $params[$key] ??= $value;
        }

        return $params;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'screen' => $this->screen,
            'params' => $this->params,
            'label' => $this->label,
            'defaults' => $this->defaults,
        ];
    }
}
