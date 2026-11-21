<?php

namespace App\Modules\MiniApps\Platform;

/**
 * A card another mini app offers while the member is looking at one of its records.
 *
 * The card carries a resolved deep link, so tapping it always lands inside the
 * provider app on the right record instead of on a generic list.
 */
final class RelatedCard
{
    /**
     * @param  array<string, mixed>  $params
     */
    private function __construct(
        public readonly string $app,
        public readonly string $link,
        public readonly array $params,
        public readonly string $label,
        public readonly ?string $note = null,
        public readonly string $group = 'related',
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public static function make(
        string $app,
        string $link,
        array $params = [],
        ?string $label = null,
        ?string $note = null,
        string $group = 'related',
    ): self {
        return new self($app, $link, $params, $label ?? '', $note, $group);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?DeepLink $resolved = null): array
    {
        return array_filter([
            'app' => $this->app,
            'link' => $this->link,
            'params' => $this->params,
            'label' => $this->label !== '' ? $this->label : null,
            'note' => $this->note,
            'group' => $this->group,
            'target' => $resolved?->toArray(),
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function key(): string
    {
        $params = $this->params;
        ksort($params);

        return $this->app.'.'.$this.link.':'.http_build_query($params);
    }
}
