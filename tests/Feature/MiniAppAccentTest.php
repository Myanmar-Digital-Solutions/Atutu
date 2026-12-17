<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\MiniAppPalette;
use App\Modules\Users\Models\User;
use Database\Seeders\MiniAppsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MiniAppAccentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_module_keeps_its_pinned_accent_when_admin_edits_the_tile(): void
    {
        $this->seed(MiniAppsSeeder::class);
        $this->actingAs(User::factory()->admin()->create());

        $jobs = MiniApp::query()->where('slug', 'jobs')->firstOrFail();

        $this->patch(route('admin.miniapps.apps.update', $jobs), [
            'name' => 'Jobs',
            'slug' => 'jobs',
            'description' => 'Find work and hire talent nearby.',
            'icon' => 'work',
            'color' => '#FF6B6B',
            'position' => $jobs->position,
            'is_active' => true,
        ])->assertRedirect(route('admin.miniapps.apps'));

        $this->assertSame(strtoupper(MiniAppPalette::color('jobs')), strtoupper((string) $jobs->fresh()->color));
    }

    public function test_a_custom_tile_cannot_take_a_colour_a_module_already_owns(): void
    {
        $this->seed(MiniAppsSeeder::class);
        $this->actingAs(User::factory()->admin()->create());

        $this->post(route('admin.miniapps.apps.store'), [
            'name' => 'Rockets',
            'slug' => 'rockets',
            'color' => MiniAppPalette::color('jobs'),
            'is_active' => true,
        ])->assertSessionHasErrors('color');

        $this->assertDatabaseMissing('mini_apps', ['slug' => 'rockets']);
    }

    public function test_a_custom_tile_cannot_duplicate_another_tile(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->post(route('admin.miniapps.apps.store'), [
            'name' => 'Rockets',
            'slug' => 'rockets',
            'is_active' => true,
        ])->assertRedirect(route('admin.miniapps.apps'));

        $assigned = MiniApp::query()->where('slug', 'rockets')->value('color');

        $this->post(route('admin.miniapps.apps.store'), [
            'name' => 'Gardens',
            'slug' => 'gardens',
            'color' => $assigned,
            'is_active' => true,
        ])->assertSessionHasErrors('color');

        $this->assertDatabaseMissing('mini_apps', ['slug' => 'gardens']);
    }

    public function test_the_registry_pins_one_accent_and_gradient_per_module(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/mini-apps')->assertOk();

        $jobs = collect($response->json('data'))->firstWhere('slug', 'jobs');
        $accent = strtoupper((string) MiniAppPalette::color('jobs'));

        $this->assertSame($accent, strtoupper((string) $jobs['color']));
        $this->assertSame($accent, strtoupper((string) $jobs['gradient'][0]));

        $accents = MiniAppPalette::normalized();
        $custom = [];

        foreach ((array) $response->json('data') as $tile) {
            $slug = (string) $tile['slug'];
            $color = strtoupper((string) $tile['color']);

            if (isset($accents[$slug])) {
                $this->assertSame($accents[$slug], $color, "Tile [{$slug}] is served another module accent.");

                continue;
            }

            $this->assertNotContains($color, array_values($accents), "Custom tile [{$slug}] borrows a module accent.");
            $custom[$slug] = $color;
        }

        $this->assertSame(
            count($custom),
            count(array_unique(array_values($custom))),
            'Two custom tiles share an accent colour.',
        );
    }

    public function test_the_client_config_ships_the_accent_of_every_module(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $accents = $this->getJson('/api/v1/app/config')
            ->assertOk()
            ->assertJsonCount(count(MiniAppPalette::COLORS), 'data.mini_apps.accents')
            ->json('data.mini_apps.accents');

        foreach (MiniAppPalette::COLORS as $slug => $color) {
            $this->assertSame(strtoupper($color), strtoupper((string) $accents[$slug]['color']));
            $this->assertSame(strtoupper($color), strtoupper((string) $accents[$slug]['gradient'][0]));
        }
    }

    public function test_the_web_palette_carries_the_same_accents_as_the_server(): void
    {
        $js = (string) file_get_contents(public_path('web/app.js'));
        $client = $this->clientPalette($js);
        $moduleKeys = $this->clientModuleKeys($js);

        foreach (MiniAppPalette::COLORS as $slug => $color) {
            $key = $moduleKeys[$slug] ?? $this->camel($slug);

            $this->assertArrayHasKey($key, $client, "MODULE_PALETTE is missing [{$slug}].");
            $this->assertSame(
                strtoupper($color),
                $client[$key],
                "MODULE_PALETTE [{$key}] must match the server accent for [{$slug}].",
            );
        }

        $accents = array_map('strtoupper', array_values(MiniAppPalette::COLORS));
        $moduleKeys = array_merge(array_values($moduleKeys), array_map(
            fn (string $slug): string => $this->camel($slug),
            array_keys(MiniAppPalette::COLORS),
        ));

        foreach ($client as $key => $color) {
            if (in_array($key, $moduleKeys, true)) {
                continue;
            }

            $this->assertNotContains(
                $color,
                $accents,
                "MODULE_PALETTE [{$key}] is not a module and must not borrow a module accent.",
            );
        }
    }

    public function test_a_manifest_never_wears_another_modules_accent(): void
    {
        $accents = MiniAppPalette::normalized();

        // The vendor portal is the merchant's own view of the Businesses module.
        $sameDomain = ['vendor' => 'businesses'];

        foreach (app(ManifestRegistry::class)->all() as $manifest) {
            $slug = $manifest->slug();
            $color = strtoupper($manifest->color());
            $home = $sameDomain[$slug] ?? $slug;

            if (! isset($accents[$home])) {
                $this->assertNotContains(
                    $color,
                    array_values($accents),
                    "Module [{$slug}] borrows a pinned accent.",
                );

                continue;
            }

            $this->assertSame(
                $accents[$home],
                $color,
                "Module [{$slug}] is painted outside the [{$home}] accent.",
            );
        }
    }

    public function test_the_web_bills_tiles_stay_inside_the_bills_accent(): void
    {
        $js = (string) file_get_contents(public_path('web/app.js'));

        preg_match('/const BILL_CATEGORY_COLORS = \{(.*?)\n    \};/s', $js, $match);
        $this->assertNotEmpty($match[1] ?? '', 'Could not locate BILL_CATEGORY_COLORS in app.js.');

        preg_match_all("/'(#[0-9a-fA-F]{6})'/", $match[1], $hexes);
        $accents = MiniAppPalette::normalized();
        $own = strtoupper((string) ($accents['bills'] ?? ''));
        $foreign = array_diff_key($accents, ['bills' => null]);

        foreach ($hexes[1] as $hex) {
            $hex = strtoupper($hex);
            $owner = array_search($hex, $foreign, true);

            $this->assertTrue(
                $hex === $own || $owner === false,
                "BILL_CATEGORY_COLORS paints bills tiles with the [{$owner}] accent.",
            );
        }

        $this->assertStringNotContainsString("|| '#0e7490'", $js, 'Bills provider fallbacks must not wear the Stays accent.');
        $this->assertStringNotContainsString("|| '#0f766e'", $js, 'Delivery courier fallbacks must not wear the Wallet accent.');
    }

    public function test_the_web_stylesheets_keep_module_chrome_in_its_own_accent(): void
    {
        $families = [
            'dict' => 'dictionary',
            'bill' => 'bills',
            'delivery' => 'delivery',
            'member' => 'membership',
            'price' => 'market-prices',
            'mindful' => 'mindfulness',
            'padee' => 'mindfulness',
            'paded' => 'mindfulness',
            'reward' => 'rewards',
            'cinema' => 'cinema',
            'hire' => 'hireme',
            'job' => 'jobs',
            'coupon' => 'coupons',
            'wallet' => 'wallet',
            'stay' => 'stays',
            'advert' => 'advertise',
            'nearby' => 'nearby',
            'weather' => 'weather',
            'moment' => 'moments',
            'bus' => 'bus-guide',
            'taxi' => 'taxi',
            'learn' => 'learning',
            'market' => 'marketplace',
        ];

        // Status, favourite, rating and user-chosen colours describe content, not module identity.
        $semantic = '/rating|fav|warning|danger|success|storm|pinned|miss|best|banner|note|status'
            . '|cod|signal|is-violet|is-amber|pending|credit|debit|fee|\.done|complete/';

        $accents = MiniAppPalette::normalized();
        $offending = [];
        $selector = '';

        foreach (file(public_path('web/styles.css')) as $line) {
            if (preg_match('/^\s*([^{}@]*?)\{/', $line, $match)) {
                $selector = trim($match[1]);
            }

            if ($selector === '' || preg_match($semantic, $selector)) {
                continue;
            }

            if (! preg_match('/\.([a-z]+)[a-z0-9-]*/i', $selector, $match)) {
                continue;
            }

            $home = $families[strtolower($match[1])] ?? null;

            if ($home === null) {
                continue;
            }

            $own = $accents[$home] ?? '';

            foreach ($accents as $slug => $hex) {
                if ($slug === $home || $hex === $own) {
                    continue;
                }

                $decimal = (int) hexdec(substr($hex, 1));
                $rgb = 'rgba('.implode(', ', [
                    ($decimal >> 16) & 255,
                    ($decimal >> 8) & 255,
                    $decimal & 255,
                ]).')';

                if (stripos($line, $hex) === false && stripos($line, $rgb) === false) {
                    continue;
                }

                $offending[] = "{$selector} ({$home}) wears the {$slug} accent";

                break;
            }
        }

        $this->assertSame([], $offending, 'Module chrome must stay in its own accent.');
    }

    /**
     * @return array<string, string>
     */
    private function clientPalette(string $js): array
    {
        preg_match('/const MODULE_PALETTE = \{(.*?)\n    \};/s', $js, $match);
        $this->assertNotEmpty($match[1] ?? '', 'Could not locate MODULE_PALETTE in app.js.');

        preg_match_all("/^\s+'?([A-Za-z]+)'?:\s*'(#[0-9a-fA-F]{6})',/m", $match[1], $entries);

        return array_combine($entries[1], array_map('strtoupper', $entries[2]));
    }

    /**
     * @return array<string, string>
     */
    private function clientModuleKeys(string $js): array
    {
        preg_match('/const MODULE_SLUG_KEYS = \{(.*?)\n    \};/s', $js, $match);
        $this->assertNotEmpty($match[1] ?? '', 'Could not locate MODULE_SLUG_KEYS in app.js.');

        preg_match_all("/^\s+'?([a-z-]+)'?: '([A-Za-z]+)',/m", $match[1], $pairs);

        return array_combine($pairs[1], $pairs[2]);
    }

    private function camel(string $slug): string
    {
        return (string) preg_replace_callback('/-([a-z])/', fn (array $match): string => strtoupper($match[1]), $slug);
    }
}
