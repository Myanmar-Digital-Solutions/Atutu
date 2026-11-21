<?php

namespace Tests\Unit;

use App\Modules\MiniApps\Support\MiniAppPalette;
use PHPUnit\Framework\TestCase;

class MiniAppPaletteTest extends TestCase
{
    public function test_every_module_has_a_unique_accent_colour(): void
    {
        $colors = array_map('strtoupper', MiniAppPalette::COLORS);

        $duplicates = array_filter(array_count_values($colors), static fn (int $count): bool => $count > 1);

        $this->assertSame([], $duplicates, 'Duplicated module colours: '.json_encode($duplicates));
    }

    public function test_gradients_use_the_module_accent_as_the_first_stop(): void
    {
        foreach (MiniAppPalette::COLORS as $slug => $color) {
            $gradient = MiniAppPalette::gradient($slug);

            $this->assertSame([$color, MiniAppPalette::darken($color)], $gradient);
        }
    }

    public function test_unknown_slugs_have_no_palette_colour(): void
    {
        $this->assertNull(MiniAppPalette::color('not-a-module'));
        $this->assertNull(MiniAppPalette::gradient('not-a-module'));
    }
}
