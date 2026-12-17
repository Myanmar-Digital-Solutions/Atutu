<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The navigation layer on /admin: the palette index the whole console feeds, the
 * pinned strip it fills and the breadcrumb that says where a screen sits.
 */
class AdminNavigationSpeedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The screen list the palette searches, lifted out of the page that ships it.
     *
     * @return array<int, array{group: string, label: string, href: string}>
     */
    private function index(string $html): array
    {
        $this->assertMatchesRegularExpression(
            '#<script type="application/json" data-admin-nav>.*?</script>#s',
            $html,
            'the layout has to ship the screens the palette searches',
        );

        preg_match('#data-admin-nav>(.*?)</script>#s', $html, $match);
        $index = json_decode($match[1], true);

        $this->assertIsArray($index, 'the screen list has to be readable JSON');

        return $index;
    }

    /**
     * @param  array<int, array{group: string, label: string, href: string}>  $index
     * @return list<string>
     */
    private function paths(array $index): array
    {
        return array_column($index, 'href');
    }

    /**
     * The sidebar as the page renders it, path only, so it can be compared with the index.
     *
     * @return list<string>
     */
    private function sidebar(string $html): array
    {
        preg_match_all('#<a href="([^"]+)" class="nav-link[^"]*"#', $html, $links);

        return array_values(array_filter(array_map(
            static fn (string $href): string => (string) parse_url($href, PHP_URL_PATH),
            $links[1]
        )));
    }

    /**
     * The crumb trail as a reader sees it, without the markup around it.
     *
     * @return array<int, string>
     */
    private function trail(string $html): array
    {
        $this->assertMatchesRegularExpression('#<nav class="crumbs"[^>]*>.*?</nav>#s', $html);

        preg_match('#<nav class="crumbs"[^>]*>(.*?)</nav>#s', $html, $match);
        $plain = trim((string) preg_replace('#\s+#', ' ', strip_tags($match[1])));

        return array_values(array_filter(array_map('trim', explode('/', $plain))));
    }

    public function test_the_layout_offers_a_palette_and_a_trigger(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/admin/users')
            ->assertOk()
            ->assertSee('data-palette-open', false)
            ->assertSee('Jump to a screen', false)
            ->assertSee('data-pinned-nav', false)
            ->assertSee('admin-palette.js', false);
    }

    public function test_the_index_holds_the_sidebar_and_the_screens_below_it(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $html = $this->get('/admin/users')->assertOk()->getContent();
        $index = $this->index($html);

        $this->assertGreaterThan(250, count($index), 'the index is the console, not the sidebar');

        foreach ($index as $screen) {
            $this->assertSame(['group', 'label', 'href'], array_keys($screen));
            $this->assertStringContainsString('/admin', $screen['href']);
        }

        foreach (['Dashboard', 'Analytics', 'Members', 'Reports'] as $expected) {
            $this->assertContains($expected, array_column($index, 'label'));
        }

        // The sidebar is a subset of the index, so the two can never drift apart.
        foreach ($this->sidebar($html) as $href) {
            $this->assertContains($href, $this->paths($index), "{$href} is linked but not searchable");
        }
    }

    public function test_a_screen_the_sidebar_does_not_link_is_still_searchable(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $index = $this->index($this->get('/admin/users')->assertOk()->getContent());
        $labels = array_column($index, 'label');

        $this->assertNotEmpty(
            array_filter($labels, static fn (string $label): bool => str_contains($label, ' · ')),
            'a sub-screen should be named by the entry it hangs off',
        );

        foreach (['Members · Settings' => '/admin/users/settings', 'HireMe · Settings' => '/admin/hireme/settings'] as $label => $href) {
            $this->assertContains($label, $labels);
            $this->assertContains($href, $this->paths($index));
        }
    }

    public function test_the_index_leaves_out_what_a_palette_cannot_open(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach ($this->index($this->get('/admin/users')->assertOk()->getContent()) as $screen) {
            $this->assertStringNotContainsString('/export', $screen['href'], 'a download is not a screen');
            $this->assertStringNotContainsString('/login', $screen['href']);
            $this->assertStringNotContainsString('/notifications/inbox', $screen['href'], 'the bell wants JSON, not a visit');
        }
    }

    public function test_every_indexed_screen_hangs_off_a_sidebar_section(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $index = $this->index($this->get('/admin/users')->assertOk()->getContent());

        $this->assertSame(
            [],
            array_values(array_filter(array_column($index, 'group'), static fn (string $group): bool => $group === 'Console')),
            'no screen should be left without an owner section',
        );

        $sections = array_values(array_unique(array_column($index, 'group')));
        sort($sections);

        $this->assertSame(
            ['Commerce', 'Engagement', 'Locations', 'Moderation', 'Overview', 'System'],
            $sections,
        );
    }

    public function test_the_breadcrumb_names_the_section_a_screen_belongs_to(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->assertSame(
            ['Admin', 'Moderation', 'Reports'],
            $this->trail($this->get('/admin/reports')->assertOk()->getContent()),
        );
    }

    public function test_a_detail_screen_wears_its_sections_breadcrumb(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $member = User::factory()->create(['name' => 'Thida']);

        $this->assertSame(
            ['Admin', 'Moderation', 'Members'],
            $this->trail($this->get('/admin/users/'.$member->id)->assertOk()->getContent()),
        );
    }

    public function test_a_sub_screen_is_breadcrumbed_under_the_entry_that_owns_it(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->assertSame(
            ['Admin', 'Commerce', 'HireMe', 'Settings'],
            $this->trail($this->get('/admin/hireme/settings')->assertOk()->getContent()),
        );
    }

    public function test_a_member_is_never_handed_the_console_chrome(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->get('/admin/users');

        $response->assertForbidden();
        $this->assertStringNotContainsString('data-admin-nav', $response->getContent());
    }
}
