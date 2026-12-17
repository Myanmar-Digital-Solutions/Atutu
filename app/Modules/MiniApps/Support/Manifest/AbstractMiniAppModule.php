<?php

namespace App\Modules\MiniApps\Support\Manifest;

use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Contracts\MiniAppStatusProvider;
use App\Modules\MiniApps\Support\BuildsTileStatus;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\MiniAppPalette;
use App\Modules\Users\Models\User;

/**
 * Shorthand base for a mini app manifest: state the tile facts as properties,
 * override only the wiring that exists, and answer `statusFor()` when the app has
 * something worth showing under its tile.
 */
abstract class AbstractMiniAppModule implements MiniAppModule
{
    use BuildsTileStatus;

    protected string $slug = '';

    protected string $name = '';

    protected string $description = '';

    protected string $icon = 'apps';

    protected string $color = '#3390EC';

    protected int $position = 0;

    protected string $module = '';

    protected string $appVersion = '1.0';

    /**
     * One of BundleTier's three values. Left unset, the app ships inside the binary.
     */
    protected string $delivery = BundleTier::NATIVE;

    /**
     * Null derives the answer from `$delivery`; set it only for the hybrid case where a
     * compiled screen exists but a fresher bundle should be fetched over it.
     */
    protected ?bool $downloadable = null;

    protected ?string $minHostVersion = null;

    protected bool $financial = false;

    protected bool $tile = true;

    protected ?string $status = null;

    public function slug(): string
    {
        return $this->slug;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function icon(): string
    {
        return $this->icon;
    }

    public function color(): string
    {
        // The palette is the pin: a module wearing another module's accent is a bug, not a setting.
        return MiniAppPalette::color($this->slug) ?? $this->color;
    }

    public function position(): int
    {
        return $this->position;
    }

    public function module(): string
    {
        return $this->module !== '' ? $this->module : $this->slug;
    }

    public function version(): string
    {
        return $this->appVersion;
    }

    public function delivery(): string
    {
        return BundleTier::normalize($this->delivery);
    }

    public function isDownloadable(): bool
    {
        return $this->downloadable ?? BundleTier::isRemote($this->delivery());
    }

    public function minHostVersion(): ?string
    {
        return $this->minHostVersion === null || $this->minHostVersion === ''
            ? null
            : $this->minHostVersion;
    }

    public function provides(): array
    {
        return [];
    }

    public function consumes(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function publishes(): array
    {
        return [];
    }

    public function links(): array
    {
        return [];
    }

    public function notifications(): array
    {
        return [];
    }

    public function searches(): array
    {
        return [];
    }

    public function entities(): array
    {
        return [];
    }

    public function relatedApps(): array
    {
        return [];
    }

    public function statusClass(): ?string
    {
        return $this->status;
    }

    /**
     * The line drawn under the tile. Manifests answer it directly, or delegate to a
     * status provider class when the summary needs collaborators.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $class = $this->statusClass();

        if ($class === null) {
            return null;
        }

        $provider = app($class);

        return $provider instanceof MiniAppStatusProvider ? $provider->forUser($user) : null;
    }

    public function isFinancial(): bool
    {
        return $this->financial;
    }

    public function isLauncherTile(): bool
    {
        return $this->tile;
    }

    public function link(string $key): ?MiniAppLink
    {
        return $this->links()[$key] ?? null;
    }

    /**
     * The tile's landing link, defaulting to a screen named after the slug.
     */
    public function homeLink(): MiniAppLink
    {
        return $this->link('home') ?? MiniAppLink::make('home', $this->slug);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'slug' => $this->slug(),
            'name' => $this->name(),
            'description' => $this->description(),
            'icon' => $this->icon(),
            'color' => $this->color(),
            'position' => $this->position(),
            'module' => $this->module(),
            'version' => $this->version(),
            'delivery' => $this->delivery(),
            'downloadable' => $this->isDownloadable(),
            'min_host_version' => $this->minHostVersion(),
            'financial' => $this->isFinancial(),
            'launcher_tile' => $this->isLauncherTile(),
            'provides' => $this->provides(),
            'consumes' => $this->consumes(),
            'publishes' => $this->publishes(),
            'entities' => $this->entities(),
            'related_apps' => $this->relatedApps(),
            'links' => array_map(
                static fn (MiniAppLink $link): array => $link->toArray(),
                array_values($this->links()),
            ),
            'searches' => array_map(
                static fn (MiniAppSearch $search): array => $search->toArray(),
                array_values($this->searches()),
            ),
            'notifications' => array_map(
                static fn (NotificationRoute $route): array => $route->toArray(),
                array_values($this->notifications()),
            ),
        ];
    }
}
