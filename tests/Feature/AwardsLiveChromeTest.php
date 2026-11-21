<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The awards, live sports and Shorts screens are the part of these features a member
 * actually touches, and a browser cannot be driven in this environment — so these
 * tests read the client script and the stylesheet directly and prove the two agree:
 * every screen the API can hand out has a builder, and every class that builder
 * emits has a rule. It is not a screenshot, but it does catch the two failures a
 * screenshot would show: a deep link that opens nothing and chrome that renders
 * as unstyled text.
 *
 * @internal
 */
class AwardsLiveChromeTest extends TestCase
{
    public function test_awards_and_live_screens_have_a_client_builder(): void
    {
        $js = $this->clientScript();

        foreach (
            [
                'awards' => 'awardsView',
                'awards-edition' => 'awardEditionView',
                'awards-votes' => 'awardVotesView',
                'awards-nominee' => 'buildAwardNominee',
                'awards-category' => 'buildAwardCategory',
                'awards-results' => 'buildAwardResults',
                'awards-hall' => 'buildAwardsHall',
                'awards-nominations' => 'buildAwardNominations',
                'awards-supporters' => 'buildAwardSupporters',
                'awards-ballot' => 'buildAwardBallot',
                'awards-rules' => 'buildAwardRules',
                'awards-impact' => 'buildAwardImpact',
                'event-live' => 'buildEventLive',
                'live' => 'buildLiveHub',
                'live-match' => 'buildLiveMatch',
                'shorts' => 'buildShortsFeed',
                'short-creator' => 'buildShortCreator',
            ] as $screen => $builder
        ) {
            $this->assertMatchesRegularExpression(
                "/case '".$screen."':/",
                $js,
                "The client never handles the [{$screen}] screen, so nothing opens when the app routes to it."
            );
            $this->assertMatchesRegularExpression(
                "/function {$builder}\(/",
                $js,
                "The [{$screen}] screen has no [{$builder}] builder."
            );
        }
    }

    public function test_awards_and_live_chrome_is_styled_in_the_loaded_stylesheet(): void
    {
        $css = $this->stylesheet();

        foreach ($this->emittedClassTokens() as $token) {
            $this->assertMatchesRegularExpression(
                "/\.".preg_quote($token, '/').'\b/',
                $css,
                "[{$token}] is painted by an awards, live or Shorts screen but has no rule in styles.css, so it renders unstyled."
            );
        }
    }

    /**
     * @return list<string>
     */
    private function emittedClassTokens(): array
    {
        preg_match_all("/class: '([^']+)'/", $this->clientScript(), $matches);

        $tokens = [];

        foreach ($matches[1] as $value) {
            foreach (preg_split('/\s+/', trim($value)) as $token) {
                if (preg_match('/^(award|live|short)[a-z0-9-]+$/', $token)) {
                    $tokens[] = $token;
                }
            }
        }

        return array_values(array_unique($tokens));
    }

    private function clientScript(): string
    {
        $path = public_path('web/app.js');
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * The Awards manifest hands out a `view` default per link so a notification or a
     * launcher tile lands on one screen instead of the list. Every value it sends has to
     * be answered by the client's awards dispatcher, or the link quietly opens the
     * ceremony list and the member never sees what was promised to them.
     */
    public function test_awards_manifest_view_links_are_routed_by_the_client(): void
    {
        $manifest = (string) file_get_contents(app_path('Modules/Awards/Support/Manifests/AwardsManifest.php'));
        preg_match_all("/'view' => '([a-z-]+)'/", $manifest, $matches);
        $this->assertNotEmpty($matches[1], 'The Awards manifest is expected to link into named views.');

        foreach (array_unique($matches[1]) as $view) {
            $this->assertStringContainsString(
                "wanted === '{$view}'",
                $this->awardsDeepLinkBlock(),
                "The manifest sends view [{$view}] but the client never routes it."
            );
        }
    }

    /**
     * A link pasted into a chat group has to open the page it names, not the launcher.
     */
    public function test_shared_awards_links_have_a_url_entry_point(): void
    {
        $js = $this->clientScript();

        $this->assertMatchesRegularExpression('/function openAwardsDeepLink\(/', $js);
        $this->assertMatchesRegularExpression('/openContentDeepLink\(\);\s*openAwardsDeepLink\(\);/', $js);

        foreach (["params.get('awards')", "params.get('category')", "params.get('nominee')"] as $needle) {
            $this->assertStringContainsString($needle, $js, "The client reads no [{$needle}] query parameter.");
        }
    }

    /**
     * The awards branch of the notification router, up to the end of its case block.
     */
    private function awardsDeepLinkBlock(): string
    {
        $js = $this->clientScript();
        $start = strpos($js, "case 'awards': {");
        $this->assertNotFalse($start, 'The client has no awards branch in its notification router.');
        $tail = substr($js, $start, 1600);
        $end = strpos($tail, "\n            }");

        return $end === false ? $tail : substr($tail, 0, $end);
    }

    private function stylesheet(): string
    {
        $path = public_path('web/styles.css');
        $this->assertFileExists($path);

        $html = (string) file_get_contents(public_path('web/index.html'));
        $this->assertStringContainsString('styles.css?v=', $html, 'styles.css is not linked from the client shell.');

        return (string) file_get_contents($path);
    }
}
