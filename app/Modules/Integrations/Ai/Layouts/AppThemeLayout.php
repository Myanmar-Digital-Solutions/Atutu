<?php

namespace App\Modules\Integrations\Ai\Layouts;

use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Settings\Support\SettingsSchema;
use Illuminate\Database\Eloquent\Model;

class AppThemeLayout implements LayoutTarget
{
    public const APPEARANCES = ['system', 'light', 'dark'];

    public const SIDEBARS = ['dark', 'light', 'brand'];

    public const FONTS = ['Instrument Sans', 'Inter', 'Poppins', 'Roboto', 'System UI'];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly SettingsSchema $schema,
    ) {}

    public function key(): string
    {
        return 'app_theme';
    }

    public function label(): string
    {
        return 'Platform theme';
    }

    public function subjectModel(): ?string
    {
        return null;
    }

    public function findSubject(int $subjectId): ?Model
    {
        return null;
    }

    public function candidates(int $limit): array
    {
        return [];
    }

    public function facts(?Model $subject): array
    {
        return [
            'app_name' => (string) config('app.name', 'Atutu'),
            'current' => [
                'primary_color' => (string) config('atutu.theme.primary_color'),
                'accent_color' => (string) config('atutu.theme.accent_color'),
                'surface_color' => (string) config('atutu.theme.surface_color'),
                'dark_mode' => (string) config('atutu.theme.dark_mode'),
                'font_family' => (string) config('atutu.theme.font_family'),
                'border_radius' => (int) config('atutu.theme.border_radius'),
                'sidebar_style' => (string) config('atutu.theme.sidebar_style'),
            ],
        ];
    }

    public function prompt(array $facts): string
    {
        $current = json_encode($facts['current'], JSON_UNESCAPED_SLASHES);
        $fonts = implode(', ', self::FONTS);
        $appearances = implode(', ', self::APPEARANCES);
        $sidebars = implode(', ', self::SIDEBARS);

        return "You set the visual theme of the {$facts['app_name']} app, a super-app used mainly in Myanmar for "
            ."chat, payments, shops, taxis, dining and cinema, on phones that are often held in daylight.\n"
            ."Current theme: {$current}.\n"
            .'Pick a calm, high-contrast palette: primary and accent are the brand colours, surface is the page '
            ."background. Colours are 6-digit hex with a leading #.\n"
            ."dark_mode is the default appearance, one of: {$appearances}.\n"
            ."font_family is one of: {$fonts}.\n"
            ."border_radius is the corner radius in pixels, 0 to 32.\n"
            ."sidebar_style is one of: {$sidebars}.\n"
            ."reason is one short sentence, at most 24 words, explaining the choice.\n"
            .'Return JSON only: {"primary_color":"#4f46e5","accent_color":"#7c3aed","surface_color":"#f4f5f8",'
            .'"dark_mode":"system","font_family":"Inter","border_radius":14,"sidebar_style":"dark","reason":"..."}';
    }

    public function normalize(array $raw, array $facts): ?array
    {
        $primary = $this->hex($raw['primary_color'] ?? null);

        if ($primary === null) {
            return null;
        }

        $current = $facts['current'];
        $accent = $this->hex($raw['accent_color'] ?? null) ?? $current['accent_color'];
        $surface = $this->hex($raw['surface_color'] ?? null) ?? $current['surface_color'];

        return [
            'primary_color' => $primary,
            'accent_color' => $accent,
            'surface_color' => $surface,
            'dark_mode' => in_array($raw['dark_mode'] ?? null, self::APPEARANCES, true)
                ? (string) $raw['dark_mode']
                : $current['dark_mode'],
            'font_family' => in_array($raw['font_family'] ?? null, self::FONTS, true)
                ? (string) $raw['font_family']
                : $current['font_family'],
            'border_radius' => min(max(0, (int) ($raw['border_radius'] ?? $current['border_radius'])), 32),
            'sidebar_style' => in_array($raw['sidebar_style'] ?? null, self::SIDEBARS, true)
                ? (string) $raw['sidebar_style']
                : $current['sidebar_style'],
            'reason' => mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($raw['reason'] ?? '')) ?? ''), 0, 200),
        ];
    }

    public function fallback(array $facts): array
    {
        return $facts['current'] + ['reason' => 'Current theme kept.'];
    }

    public function canApply(): bool
    {
        return true;
    }

    public function apply(?Model $subject, array $layout): bool
    {
        $values = [];

        foreach (['primary_color', 'accent_color', 'surface_color', 'dark_mode', 'font_family', 'border_radius', 'sidebar_style'] as $field) {
            if (array_key_exists($field, $layout)) {
                $values[$this->schema->storageKey('theme', $field)] = $layout[$field];
            }
        }

        if ($values === []) {
            return false;
        }

        $this->settings->setMany($values, 'theme');

        return true;
    }

    private function hex(mixed $value): ?string
    {
        $hex = is_string($value) ? trim($value) : '';

        return preg_match('/^#[0-9a-fA-F]{6}$/', $hex) === 1 ? strtolower($hex) : null;
    }
}
