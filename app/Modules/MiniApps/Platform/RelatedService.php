<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\MiniApps\Platform\Contracts\RelatedProvider;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Users\Models\User;
use Throwable;

/**
 * Collects the cross-app actions and cards shown on any record screen.
 *
 * A provider module may describe the exact cards for its entity; when it does not,
 * the manifest's `related_apps` list still produces honest navigation built from
 * the same deep-link table the notifications use.
 */
class RelatedService
{
    public function __construct(
        private readonly ManifestRegistry $manifests,
        private readonly DeepLinkResolver $links,
        private readonly ClassLocator $locator,
    ) {}

    /**
     * @return array{entity: string, app: string, cards: list<array<string, mixed>>, actions: list<array<string, mixed>>}
     */
    public function for(User $user, string $entityType, int $entityId): array
    {
        [$slug] = array_pad(explode('.', $entityType, 2), 2, '');
        $manifest = $this->manifests->find($slug);

        $cards = $this->providerCards($user, $entityType, $entityId);

        if ($cards === [] && $manifest !== null) {
            $cards = $this->fallbackCards($manifest->relatedApps());
        }

        $actions = [];

        foreach ($manifest?->consumes() ?? [] as $capability) {
            $actions[] = [
                'capability' => $capability,
                'provider' => $this->manifests->providerFor($capability)?->slug(),
                'label' => $this->actionLabel($capability),
            ];
        }

        return [
            'entity' => $entityType,
            'app' => $manifest?->slug() ?? $slug,
            'cards' => $this->resolve($cards),
            'actions' => $actions,
        ];
    }

    /**
     * @return list<RelatedCard>
     */
    private function providerCards(User $user, string $entityType, int $entityId): array
    {
        $cards = [];

        foreach ($this->locator->classes('app/Modules/*/Platform/*.php') as $class) {
            if (! is_a($class, RelatedProvider::class, true)) {
                continue;
            }

            /** @var RelatedProvider $provider */
            $provider = app($class);

            if ($provider->entityType() !== $entityType) {
                continue;
            }

            try {
                foreach ($provider->related($user, $entityId) as $card) {
                    $cards[$card->key()] = $card;
                }
            } catch (Throwable $exception) {
                // A sibling module being unavailable must never blank the screen.
                continue;
            }
        }

        return array_values($cards);
    }

    /**
     * @param  list<string>  $apps
     * @return list<RelatedCard>
     */
    private function fallbackCards(array $apps): array
    {
        $cards = [];

        foreach ($apps as $slug) {
            $manifest = $this->manifests->find($slug);

            if ($manifest === null) {
                continue;
            }

            $cards[] = RelatedCard::make($slug, 'home', [], $manifest->name(), $manifest->description());
        }

        return $cards;
    }

    /**
     * @param  list<RelatedCard>  $cards
     * @return list<array<string, mixed>>
     */
    private function resolve(array $cards): array
    {
        $resolved = [];

        foreach ($cards as $card) {
            $link = $this->links->to($card->app, $card->link, $card->params);

            if ($link === null) {
                continue;
            }

            $resolved[$card->key()] = $card->toArray($link);
        }

        return array_values($resolved);
    }

    private function actionLabel(string $capability): string
    {
        return ucwords(str_replace(['.', '_'], [' ', ' '], substr($capability, strpos($capability, '.') + 1)));
    }
}
