<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;

/**
 * Turns mini app link names into client-ready jumps.
 *
 * Every deep link in the product — a notification tap, a cross-app action card, a
 * search result — is produced here from the manifests, so a screen can be reached
 * in exactly one way and moving a screen only means editing one manifest.
 */
class DeepLinkResolver
{
    /**
     * The tile that always exists, whatever the registry holds.
     */
    private const FALLBACK_APP = 'notifications';

    public function __construct(private readonly ManifestRegistry $manifests) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>|null  $only
     */
    public function to(string $slug, string $linkKey = 'home', array $params = [], ?array $only = null): ?DeepLink
    {
        $manifest = $this->manifests->find($slug);

        if ($manifest === null) {
            return null;
        }

        $link = $manifest->link($linkKey) ?? ($linkKey === 'home' ? $manifest->homeLink() : null);

        if (! $link instanceof MiniAppLink) {
            return null;
        }

        return DeepLink::make($slug, $link, $params, $only);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>|null  $only
     */
    public function toTarget(string $target, array $params = [], ?array $only = null): ?DeepLink
    {
        [$slug, $linkKey] = array_pad(explode('.', $target, 2), 2, 'home');

        return $this->to($slug, $linkKey, $params, $only);
    }

    /**
     * Where a notification of this type should take the member.
     *
     * @param  array<string, mixed>  $data
     */
    public function forNotification(string $type, array $data = []): DeepLink
    {
        $routes = $this->notificationRoutes();

        foreach ([false, true] as $isPrefix) {
            foreach ($routes as $route) {
                if ($route->prefix === $isPrefix && $route->matches($type, $data)) {
                    $link = $this->toTarget($route->target, $data, $route->params === [] ? null : $route->params);

                    if ($link !== null) {
                        return $link;
                    }
                }
            }
        }

        return $this->fallback();
    }

    /**
     * @return array<string, mixed>
     */
    public function notificationTarget(string $type, array $data = []): array
    {
        $link = $this->forNotification($type, $data);

        return ['screen' => $link->screen, 'params' => $link->params];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notificationRoutes(): array
    {
        $routes = [];

        foreach ($this->manifests->all() as $manifest) {
            foreach ($manifest->notifications() as $route) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    private function fallback(): DeepLink
    {
        return $this->to(self::FALLBACK_APP, 'home')
            ?? DeepLink::make(self::FALLBACK_APP, MiniAppLink::make('home', 'notifications'));
    }
}
