<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Support\MiniAppIconSet;
use App\Modules\MiniApps\Support\MiniAppPalette;
use App\Modules\Notifications\Support\NotificationTarget;
use Database\Seeders\MiniAppsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MiniAppWiringTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private const NOTIFICATION_TYPES = [
        'message',
        'call',
        'order.digital_ready',
        'payment.refunded',
        'vendor.sale',
        'order.confirmed',
        'wallet.topup',
        'business.subscribed',
        'membership.renewed',
        'mingalarpar.redeemed',
        'job.application_received',
        'job.status_changed',
        'marketplace.offer_received',
        'pointbid.auction_won',
        'trade.inquiry',
        'moment.liked',
        'report.received',
        'award.won',
        'award.settled',
        'course.published',
        'taxi.driver_assigned',
        'trip.approaching',
        'alert.geofence',
        'ad.approved',
        'bill.paid',
        'delivery.status_changed',
        'donation.received',
        'hire.bid_received',
        'hire.invoice_issued',
        'hire.review_received',
        'hire.requested',
        'return.requested',
        'shop.return.requested',
        'unknown.event',
    ];

    public function test_every_seeded_app_has_a_colour_and_icon(): void
    {
        $this->seed(MiniAppsSeeder::class);

        $apps = MiniApp::query()->orderBy('position')->get();

        $this->assertGreaterThanOrEqual(38, $apps->count());
        $this->assertSame($apps->pluck('slug')->unique()->count(), $apps->count(), 'Mini app slugs must be unique.');

        $icons = MiniAppIconSet::all();

        foreach ($apps as $app) {
            $this->assertNotNull(
                MiniAppPalette::color($app->slug),
                "Mini app [{$app->slug}] has no colour in MiniAppPalette.",
            );
            $this->assertArrayHasKey(
                $app->icon,
                $icons,
                "Mini app [{$app->slug}] uses icon [{$app->icon}] that MiniAppIconSet cannot render.",
            );
        }
    }

    public function test_client_palette_icon_search_and_intent_maps_cover_every_seeded_app(): void
    {
        $this->seed(MiniAppsSeeder::class);

        $js = $this->clientScript();
        $paletteKeys = $this->blockKeys($js, 'MODULE_PALETTE');
        $slugKeys = $this->slugKeyMap($js);
        $iconKeys = $this->blockKeys($js, 'MINI_APP_ICONS');
        $myanmarKeys = $this->blockKeys($js, 'MINI_SERVICE_MYANMAR');
        $intentSlugs = $this->intentSlugs($js);

        foreach (MiniApp::query()->get() as $app) {
            $paletteKey = $slugKeys[$app->slug] ?? $this->camel($app->slug);

            $this->assertContains($paletteKey, $paletteKeys, "MODULE_PALETTE is missing [{$app->slug}].");
            $this->assertContains($app->icon, $iconKeys, "MINI_APP_ICONS is missing icon [{$app->icon}].");
            $this->assertContains($app->slug, $myanmarKeys, "MINI_SERVICE_MYANMAR is missing [{$app->slug}].");
            $this->assertContains($app->slug, $intentSlugs, "MINI_HOME_INTENTS is missing [{$app->slug}].");
        }
    }

    public function test_client_can_open_every_notification_screen_the_api_sends(): void
    {
        $js = $this->clientScript();

        preg_match('/function notificationTargetView\(screen, params\) \{(.*?)\n    \}/s', $js, $viewMatch);
        $this->assertNotEmpty($viewMatch[1] ?? '', 'Could not locate notificationTargetView in app.js.');

        preg_match_all("/case '([a-z_-]+)':/", $viewMatch[1], $viewCases);
        $handled = $viewCases[1];

        preg_match('/function openNotificationTarget\(target\) \{(.*?)\n    \}\n/s', $js, $openMatch);
        $this->assertNotEmpty($openMatch[1] ?? '', 'Could not locate openNotificationTarget in app.js.');

        preg_match_all("/screen === '([a-z_-]+)'/", $openMatch[1], $specialCases);
        $handled = array_merge($handled, $specialCases[1]);

        $screens = [];

        foreach (self::NOTIFICATION_TYPES as $type) {
            $screens[] = NotificationTarget::forType($type, ['conversation_id' => 1])['screen'];
        }

        foreach (array_unique($screens) as $screen) {
            $this->assertContains(
                $screen,
                $handled,
                "Notifications for screen [{$screen}] have no client deep link in app.js.",
            );
        }
    }

    private function clientScript(): string
    {
        $path = public_path('web/app.js');
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * @return list<string>
     */
    private function blockKeys(string $js, string $constant): array
    {
        preg_match('/const '.preg_quote($constant, '/').' = \{(.*?)\n    \};/s', $js, $match);
        $this->assertNotEmpty($match[1] ?? '', "Could not locate {$constant} in app.js.");

        preg_match_all("/^\s+'?([A-Za-z_-]+)'?:/m", $match[1], $keys);

        return $keys[1];
    }

    /**
     * @return array<string, string>
     */
    private function slugKeyMap(string $js): array
    {
        preg_match('/const MODULE_SLUG_KEYS = \{(.*?)\n    \};/s', $js, $match);
        $this->assertNotEmpty($match[1] ?? '', 'Could not locate MODULE_SLUG_KEYS in app.js.');

        preg_match_all("/^\s+'?([a-z-]+)'?: '([A-Za-z]+)',/m", $match[1], $pairs);

        return array_combine($pairs[1], $pairs[2]);
    }

    /**
     * @return list<string>
     */
    private function intentSlugs(string $js): array
    {
        preg_match('/const MINI_HOME_INTENTS = \[(.*?)\n    \];/s', $js, $match);
        $this->assertNotEmpty($match[1] ?? '', 'Could not locate MINI_HOME_INTENTS in app.js.');

        preg_match_all("/slugs: \[(.*?)\]/s", $match[1], $groups);

        $slugs = [];

        foreach ($groups[1] as $group) {
            preg_match_all("/'([a-z-]+)'/", $group, $values);
            $slugs = array_merge($slugs, $values[1]);
        }

        return array_values(array_unique($slugs));
    }

    private function camel(string $slug): string
    {
        return (string) preg_replace_callback('/-([a-z])/', fn (array $match): string => strtoupper($match[1]), $slug);
    }
}
