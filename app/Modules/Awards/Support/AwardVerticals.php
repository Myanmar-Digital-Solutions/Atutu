<?php

namespace App\Modules\Awards\Support;

use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use Illuminate\Support\Str;

/**
 * Which parts of the platform may host an award, without naming them in two places.
 *
 * The brief is one awards workflow that works across every Atutu mini-app, which is only
 * worth having if a new mini-app becomes eligible for awards by existing. So the list is read
 * from the manifest registry — the same discovery the launcher uses — rather than from a
 * hard-coded enum that would need editing every time somebody ships an app.
 *
 * A category carries a vertical, not a copy of an app's rules. That is what keeps one engine
 * deciding every award on the platform to the same published standard, while a Shop award and
 * a Taxi award still queue separately for their own reviewers.
 */
final class AwardVerticals
{
    /** Present so a season is not obliged to belong to any one app. */
    public const GENERAL = 'general';

    public const MAX = 80;

    public function __construct(private readonly ManifestRegistry $manifests) {}

    /**
     * Every vertical an operator may pick, `general` first.
     *
     * @return list<string>
     */
    public function available(): array
    {
        $configured = config('atutu.awards.verticals');

        $slugs = is_array($configured) && $configured !== []
            ? array_map(static fn ($slug): string => (string) $slug, $configured)
            : $this->manifests->tileSlugs();

        $verticals = [self::GENERAL];

        foreach ($slugs as $slug) {
            $slug = Str::slug($slug);

            if ($slug !== '' && $slug !== self::GENERAL && $slug !== 'awards') {
                $verticals[] = $slug;
            }
        }

        return array_slice(array_values(array_unique($verticals)), 0, self::MAX);
    }

    public function isKnown(?string $vertical): bool
    {
        $vertical = self::key($vertical);

        return $vertical === null || in_array($vertical, $this->available(), true);
    }

    public static function key(?string $vertical): ?string
    {
        $key = Str::slug((string) $vertical);

        return $key === '' ? null : $key;
    }

    /**
     * The vertical a category belongs to, defaulting to `general` so a category created
     * before this column existed still appears in exactly one queue rather than none.
     */
    public static function forCategory(?string $vertical): string
    {
        return self::key($vertical) ?? self::GENERAL;
    }

    /**
     * The manifest behind a vertical, when there is one — used to borrow its name and icon
     * so an awards queue reads "Dining" the way the launcher writes it.
     */
    public function manifestFor(?string $vertical): ?MiniAppModule
    {
        $key = self::key($vertical);

        return $key === null ? null : $this->manifests->find($key);
    }

    /**
     * @return array<string, string> vertical => display label
     */
    public function labels(): array
    {
        $labels = [];

        foreach ($this->available() as $vertical) {
            $labels[$vertical] = $this->manifestFor($vertical)?->name() ?? Str::headline($vertical);
        }

        return $labels;
    }
}
