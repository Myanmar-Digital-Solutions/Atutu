<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\MiniApps\Support\Manifest\MiniAppLink;

/**
 * A resolved jump into a mini app, ready to hand to any client.
 */
final class DeepLink
{
    /**
     * @param  array<string, mixed>  $params
     */
    private function __construct(
        public readonly string $app,
        public readonly string $link,
        public readonly string $screen,
        public readonly array $params = [],
        public readonly string $label = '',
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>|null  $only  narrower whitelist than the link's own
     */
    public static function make(string $app, MiniAppLink $link, array $params = [], ?array $only = null): self
    {
        return new self($app, $link->key, $link->screen, $link->filterParams($params, $only), $link->label);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'app' => $this->app,
            'link' => $this->link,
            'screen' => $this->screen,
            'params' => $this->params,
            'label' => $this->label,
        ];
    }
}
