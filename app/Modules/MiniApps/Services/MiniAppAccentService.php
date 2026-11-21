<?php

namespace App\Modules\MiniApps\Services;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Support\MiniAppPalette;
use Illuminate\Validation\ValidationException;

/**
 * Keeps one accent colour pinned to one module.
 *
 * Seeded modules always resolve to their MiniAppPalette accent, so an admin
 * edit can never drift a tile away from the colour its screens use. Tiles
 * outside the palette get a colour from the free pool and are refused any
 * accent another module already owns.
 */
class MiniAppAccentService
{
    /**
     * @var list<string>
     */
    private const FREE_COLORS = [
        '#3390EC',
        '#334155',
        '#10B981',
        '#F97316',
        '#EF4444',
        '#A855F7',
        '#64748B',
        '#14B8A6',
    ];

    public function pinned(string $slug): ?string
    {
        return MiniAppPalette::color($slug);
    }

    public function normalize(?string $hex): ?string
    {
        return MiniAppPalette::hex($hex);
    }

    /**
     * @param  int|null  $ignoreId  the row being edited, so it never blocks itself
     *
     * @throws ValidationException
     */
    public function assign(string $slug, ?string $requested, ?int $ignoreId = null): string
    {
        $pinned = $this->pinned($slug);

        if ($pinned !== null) {
            return $pinned;
        }

        $color = $this->normalize($requested) ?? $this->firstFreeColor($ignoreId);

        if ($color === null) {
            throw ValidationException::withMessages([
                'color' => 'Every launcher colour is in use. Pick one of the free colours or retire a tile first.',
            ]);
        }

        if ($this->isReserved($color)) {
            throw ValidationException::withMessages([
                'color' => 'This colour belongs to a module. Custom tiles can only use one of the free colours.',
            ]);
        }

        $owner = MiniApp::query()
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '<>', $ignoreId))
            ->whereRaw('UPPER(color) = ?', [$color])
            ->first();

        if ($owner !== null) {
            throw ValidationException::withMessages([
                'color' => 'Another mini app ('.$owner->name.') already uses this colour.',
            ]);
        }

        return $color;
    }

    /**
     * @return list<string>
     */
    public function freeColors(?int $ignoreId = null): array
    {
        $taken = MiniApp::query()
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '<>', $ignoreId))
            ->pluck('color')
            ->map(fn (?string $color): string => strtoupper(trim((string) $color)))
            ->all();

        return array_values(array_diff(
            array_filter(self::FREE_COLORS, fn (string $color): bool => ! $this->isReserved($color)),
            $taken,
        ));
    }

    private function firstFreeColor(?int $ignoreId): ?string
    {
        return $this->freeColors($ignoreId)[0] ?? null;
    }

    private function isReserved(string $color): bool
    {
        return in_array($color, array_values(MiniAppPalette::normalized()), true);
    }
}
