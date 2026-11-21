<?php

namespace App\Modules\Integrations\Ai\Layouts;

final class LayoutTargets
{
    /**
     * @var array<string, class-string<LayoutTarget>>
     */
    private const TARGETS = [
        'business_page' => BusinessPageLayout::class,
        'app_theme' => AppThemeLayout::class,
        'cinema_seats' => CinemaSeatLayout::class,
    ];

    /**
     * @return array<string, LayoutTarget>
     */
    public function all(): array
    {
        return array_map(
            static fn (string $class): LayoutTarget => app($class),
            self::TARGETS,
        );
    }

    public function get(string $key): ?LayoutTarget
    {
        return isset(self::TARGETS[$key]) ? app(self::TARGETS[$key]) : null;
    }

    /**
     * @return array<int, string>
     */
    public function keys(): array
    {
        return array_keys(self::TARGETS);
    }
}
