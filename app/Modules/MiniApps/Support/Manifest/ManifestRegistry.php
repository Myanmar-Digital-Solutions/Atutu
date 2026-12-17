<?php

namespace App\Modules\MiniApps\Support\Manifest;

use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Contracts\MiniAppStatusProvider;
use App\Modules\MiniApps\Platform\CapabilityRegistry;
use App\Modules\MiniApps\Platform\ClassLocator;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Bundle\BundleVersion;
use App\Modules\MiniApps\Support\MiniAppIconSet;

/**
 * Discovers every mini app manifest and answers questions across them.
 *
 * Discovery scans each module's Support/Manifests folder, cached as a class list so
 * a request never touches the filesystem twice. Nothing here knows which mini apps
 * exist — adding one is a matter of writing its manifest.
 */
class ManifestRegistry
{
    private const PATTERN = 'app/Modules/*/Support/Manifests/*.php';

    /** @var array<string, MiniAppModule>|null */
    private ?array $manifests = null;

    /** @var array<string, list<string>> slug => manifest classes that claim it */
    private array $claimedBy = [];

    public function __construct(
        private readonly ClassLocator $locator,
        private readonly CapabilityRegistry $handlers,
    ) {}

    /**
     * @return array<string, MiniAppModule>
     */
    public function all(): array
    {
        if ($this->manifests !== null) {
            return $this->manifests;
        }

        $manifests = [];
        $claimedBy = [];

        foreach ($this->classes() as $class) {
            $manifest = app($class);

            if (! $manifest instanceof MiniAppModule) {
                continue;
            }

            $claimedBy[$manifest->slug()][] = $class;

            $manifests[$manifest->slug()] ??= $manifest;
        }

        uasort($manifests, static fn (MiniAppModule $a, MiniAppModule $b): int => [$a->position(), $a->slug()] <=> [$b->position(), $b->slug()]);

        $this->claimedBy = $claimedBy;

        return $this->manifests = $manifests;
    }

    /**
     * Manifests that claim the same slug, which the launcher cannot render.
     *
     * @return array<string, list<string>>
     */
    public function duplicates(): array
    {
        $this->all();

        return array_filter($this->claimedBy, static fn (array $classes): bool => count($classes) > 1);
    }

    /**
     * @return list<string>
     */
    public function slugs(): array
    {
        return array_keys($this->all());
    }

    /**
     * The manifests drawn on the launcher grid, in tile order.
     *
     * @return array<string, MiniAppModule>
     */
    public function tiles(): array
    {
        return array_filter($this->all(), static fn (MiniAppModule $manifest): bool => $manifest->isLauncherTile());
    }

    /**
     * @return list<string>
     */
    public function tileSlugs(): array
    {
        return array_keys($this->tiles());
    }

    public function find(string $slug): ?MiniAppModule
    {
        return $this->all()[$slug] ?? null;
    }

    public function has(string $slug): bool
    {
        return isset($this->all()[$slug]);
    }

    /**
     * The mini app that publishes a capability, if any.
     */
    public function providerFor(string $capability): ?MiniAppModule
    {
        foreach ($this->all() as $manifest) {
            if (in_array($capability, $manifest->provides(), true)) {
                return $manifest;
            }
        }

        return null;
    }

    /**
     * Mini apps that are allowed to call a capability.
     *
     * @return list<string>
     */
    public function consumersOf(string $capability): array
    {
        $consumers = [];

        foreach ($this->all() as $manifest) {
            if (in_array($capability, $manifest->consumes(), true)) {
                $consumers[] = $manifest->slug();
            }
        }

        sort($consumers);

        return $consumers;
    }

    /**
     * Every edge in the interop graph, keyed by capability.
     *
     * @return array<string, array{provider: string, consumers: list<string>, financial: bool}>
     */
    public function connections(): array
    {
        $edges = [];

        foreach ($this->all() as $manifest) {
            foreach ($manifest->provides() as $capability) {
                $edges[$capability] = [
                    'provider' => $manifest->slug(),
                    'consumers' => $this->consumersOf($capability),
                    'financial' => $manifest->isFinancial(),
                ];
            }
        }

        ksort($edges);

        return $edges;
    }

    /**
     * Resolve `<app>.<link>` across the registry.
     */
    public function link(string $target): ?MiniAppLink
    {
        [$slug, $key] = array_pad(explode('.', $target, 2), 2, 'home');
        $manifest = $this->find($slug);

        if ($manifest === null) {
            return null;
        }

        return $manifest->link($key) ?? ($key === 'home' ? $manifest->homeLink() : null);
    }

    /**
     * @return list<string>
     */
    public function classes(): array
    {
        return $this->locator->classes(self::PATTERN);
    }

    public function flush(): void
    {
        $this->manifests = null;
        $this->claimedBy = [];
    }

    /**
     * Structural problems that would make the registry unsafe to trust.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $positions = [];

        foreach ($this->duplicates() as $slug => $classes) {
            $problems[] = "Mini app slug [{$slug}] is claimed by ".implode(', ', $classes).'.';
        }

        foreach ($this->all() as $slug => $manifest) {
            if (! preg_match('/^[a-z][a-z0-9-]{1,30}$/', $slug)) {
                $problems[] = "Mini app slug [{$slug}] must be lowercase kebab-case.";
            }

            if (trim($manifest->name()) === '') {
                $problems[] = "Mini app [{$slug}] has no display name.";
            }

            if ($manifest->isLauncherTile()) {
                if (isset($positions[$manifest->position()])) {
                    $problems[] = "Mini apps [{$positions[$manifest->position()]}] and [{$slug}] share position {$manifest->position()}.";
                }
                $positions[$manifest->position()] = $slug;
            }

            if (! array_key_exists($manifest->icon(), MiniAppIconSet::all())) {
                $problems[] = "Mini app [{$slug}] uses icon [{$manifest->icon()}] that MiniAppIconSet cannot render.";
            }

            if (! preg_match('/^#[0-9a-f]{6}$/i', $manifest->color())) {
                $problems[] = "Mini app [{$slug}] colour [{$manifest->color()}] is not a #rrggbb value.";
            }

            $problems = array_merge($problems, $this->capabilityProblems($manifest));
            $problems = array_merge($problems, $this->eventProblems($manifest));
            $problems = array_merge($problems, $this->linkProblems($manifest));
            $problems = array_merge($problems, $this->notificationProblems($manifest));
            $problems = array_merge($problems, $this->searchProblems($manifest));
            $problems = array_merge($problems, $this->deliveryProblems($manifest));

            $status = $manifest->statusClass();

            if ($status !== null && (! class_exists($status) || ! is_a($status, MiniAppStatusProvider::class, true))) {
                $problems[] = "Mini app [{$slug}] status provider [{$status}] is missing or does not implement MiniAppStatusProvider.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function capabilityProblems(MiniAppModule $manifest): array
    {
        $problems = [];
        $slug = $manifest->slug();

        foreach ($manifest->provides() as $capability) {
            if (! str_starts_with($capability, $slug.'.')) {
                $problems[] = "Mini app [{$slug}] provides [{$capability}] which is not namespaced to it.";
            }

            if (! preg_match('/^[a-z][a-z0-9-]*\.[a-z][a-z0-9_.]*$/', $capability)) {
                $problems[] = "Mini app [{$slug}] provides [{$capability}] with an invalid capability name.";
            }

            // Publishing a capability the broker cannot answer is worse than not
            // listing it: the caller clears the contract check and then gets a 500.
            if (! $this->handlers->has($capability)) {
                $problems[] = "Mini app [{$slug}] provides [{$capability}] but no CapabilityHandler in its Platform folder answers it.";
            }
        }

        foreach ($manifest->consumes() as $capability) {
            if ($this->providerFor($capability) === null) {
                $problems[] = "Mini app [{$slug}] consumes [{$capability}] that no mini app provides.";
            }
        }

        foreach ([$manifest->provides(), $manifest->consumes()] as $list) {
            if (count($list) !== count(array_unique($list))) {
                $problems[] = "Mini app [{$slug}] declares the same capability twice.";
            }
        }

        return $problems;
    }

    /**
     * A tier is a promise about the phone: `native` means the screen is already there,
     * `sdui` and `web` mean it has to be fetched. Marking a compiled app downloadable
     * would put a tile on the launcher with no bundle behind it, and an unparseable host
     * floor would silently offer the app to builds that cannot draw it.
     *
     * @return list<string>
     */
    private function deliveryProblems(MiniAppModule $manifest): array
    {
        $problems = [];
        $slug = $manifest->slug();
        $tier = $manifest->delivery();

        if (! BundleTier::isKnown($tier)) {
            $problems[] = "Mini app [{$slug}] delivery [{$tier}] is not one of ".implode(', ', BundleTier::ALL).'.';
        }

        if ($manifest->isDownloadable() && ! BundleTier::isRemote($tier)) {
            $problems[] = "Mini app [{$slug}] is downloadable but delivery [{$tier}] has no bundle to download.";
        }

        $floor = $manifest->minHostVersion();

        if ($floor !== null && ! BundleVersion::isValid($floor)) {
            $problems[] = "Mini app [{$slug}] min_host_version [{$floor}] is not a version like 1.2.0.";
        }

        if ($floor !== null && ! $manifest->isDownloadable()) {
            $problems[] = "Mini app [{$slug}] sets min_host_version but nothing is downloaded, so nothing can check it.";
        }

        return $problems;
    }

    /**
     * A fact nobody subscribes to is still worth publishing — the webhook relay and
     * the event log read it — but a fact that is not namespaced to its own app, or
     * that two apps claim, silently splits the graph.
     *
     * @return list<string>
     */
    private function eventProblems(MiniAppModule $manifest): array
    {
        $problems = [];
        $slug = $manifest->slug();
        $facts = $manifest->publishes();

        if (count($facts) !== count(array_unique($facts))) {
            $problems[] = "Mini app [{$slug}] publishes the same fact twice.";
        }

        foreach ($facts as $fact) {
            if (! str_starts_with($fact, $slug.'.')) {
                $problems[] = "Mini app [{$slug}] publishes [{$fact}] which is not namespaced to it.";
            }

            if (! preg_match('/^[a-z][a-z0-9-]*(\.[a-z][a-z0-9_]*){1,3}$/', $fact)) {
                $problems[] = "Mini app [{$slug}] publishes [{$fact}] with an invalid fact name.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function linkProblems(MiniAppModule $manifest): array
    {
        $problems = [];

        foreach ($manifest->links() as $key => $link) {
            if ($key !== $link->key) {
                $problems[] = "Mini app [{$manifest->slug()}] link key [{$key}] does not match [{$link->key}].";
            }

            if (trim($link->screen) === '') {
                $problems[] = "Mini app [{$manifest->slug()}] link [{$key}] has no screen.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function notificationProblems(MiniAppModule $manifest): array
    {
        $problems = [];

        foreach ($manifest->notifications() as $route) {
            [$app, $key] = array_pad(explode('.', $route->target, 2), 2, 'home');
            $target = $this->find($app);

            if ($target === null || ($target->link($key) === null && $key !== 'home')) {
                $problems[] = "Mini app [{$manifest->slug()}] notification [{$route->type}] targets unknown link [{$route->target}].";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function searchProblems(MiniAppModule $manifest): array
    {
        $problems = [];

        foreach ($manifest->searches() as $search) {
            if (! class_exists($search->model)) {
                $problems[] = "Mini app [{$manifest->slug()}] search [{$search->key}] points at missing model [{$search->model}].";
            }

            if ($manifest->link($search->link) === null && $search->link !== 'home') {
                $problems[] = "Mini app [{$manifest->slug()}] search [{$search->key}] uses unknown link [{$search->link}].";
            }
        }

        return $problems;
    }

    /**
     * Manifest classes the registry resolved from disk, for `mini-apps:discover`.
     *
     * @return list<string>
     */
    public function discoveredClasses(): array
    {
        return $this->classes();
    }
}
