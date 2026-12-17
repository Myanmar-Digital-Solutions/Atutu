<?php

namespace Tests\Unit;

use App\Modules\MiniApps\Support\MiniAppPalette;
use PHPUnit\Framework\TestCase;

class MiniAppPaletteTest extends TestCase
{
    /**
     * The brand spec paints these modules with one shared hue. Any other repeat
     * is a copy/paste mistake, so it still fails the suite.
     *
     * @var array<string, list<string>>
     */
    private const SHARED_GROUPS = [
        'green' => ['wallet', 'wellness'],
        'violet' => ['music', 'mindfulness'],
        'deep-orange' => ['restaurants', 'marketplace', 'delivery'],
        'rose' => ['promotions', 'donation', 'live'],
        'teal' => ['nearby', 'stays'],
        'sky' => ['businesses', 'flight-radar'],
        'blue' => ['bus-guide', 'bills'],
        'pink' => ['coupons', 'shorts'],
        'dark-teal' => ['mingalarpar', 'trade'],
        'emergency-red' => ['red-packet', 'weather', 'trip-alerts'],
        'purple' => ['advertise', 'cinema', 'hireme'],
        'indigo' => ['learning', 'grabit'],
        'emerald' => ['tours', 'income'],
        'government-blue' => ['public-services', 'accounting'],
    ];

    public function test_module_accents_are_valid_and_only_repeat_inside_their_group(): void
    {
        $worn = [];

        foreach (MiniAppPalette::COLORS as $slug => $color) {
            $this->assertNotNull(MiniAppPalette::hex($color), "[{$slug}] pins an invalid colour.");
            $worn[strtoupper($color)][] = $slug;
        }

        $groups = [];

        foreach (self::SHARED_GROUPS as $name => $slugs) {
            $hex = MiniAppPalette::color($slugs[0]);
            $this->assertNotNull($hex, "Group [{$name}] starts at an unbranded module.");

            foreach ($slugs as $slug) {
                $this->assertSame($hex, MiniAppPalette::color($slug), "Module [{$slug}] left the [{$name}] group.");
            }

            $groups[strtoupper((string) $hex)] = $slugs;
        }

        foreach ($worn as $hex => $slugs) {
            if (count($slugs) === 1) {
                continue;
            }

            $this->assertArrayHasKey($hex, $groups, "Colour {$hex} is worn by more than one module outside a brand group.");

            $expected = $groups[$hex];
            sort($slugs);
            sort($expected);

            $this->assertSame($expected, $slugs, "Colour {$hex} must stay inside its brand group.");
        }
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
