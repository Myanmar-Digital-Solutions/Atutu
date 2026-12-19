<?php

namespace Tests\Feature;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\DocScan\Support\DocScanService;
use App\Modules\DocScan\Support\DocScanTextService;
use App\Modules\MiniApps\Models\MiniAppConnection;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\MiniAppIconSet;
use App\Modules\MiniApps\Support\MiniAppPalette;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The scanner seen as a tile and as a neighbour, rather than as an HTTP surface.
 *
 * DocScanHttpTest proves the module's own doors. These prove the two claims only the platform
 * can falsify: that a scanner tile reaches a client that has never seen it (accent, glyph,
 * search words, the line under the tile), and that the scanner's published capabilities are
 * answerable *through another app* — including the promise that a passcode-locked scan stays
 * shut when a neighbour asks it for the words on the page.
 */
class DocScanManifestTest extends TestCase
{
    use RefreshDatabase;

    private const COLOR = '#0EA5E9';

    public function test_the_registry_trusts_the_scanner_tile(): void
    {
        $registry = $this->app->make(ManifestRegistry::class);

        $this->assertTrue($registry->has('doc-scanner'));

        $manifest = $registry->find('doc-scanner');

        $this->assertSame('doc-scanner', $manifest->slug());
        $this->assertSame('Scanner', $manifest->name());
        $this->assertSame(56, $manifest->position());
        $this->assertSame(BundleTier::NATIVE, $manifest->delivery(), 'a bundle cannot hold a shutter');
        $this->assertTrue($manifest->isLauncherTile());
        $this->assertFalse($manifest->isFinancial());
        $this->assertSame('scanner', $manifest->icon());
        $this->assertSame(self::COLOR, strtoupper($manifest->color()));
        $this->assertSame(self::COLOR, strtoupper((string) MiniAppPalette::color('doc-scanner')));
        $this->assertArrayHasKey('scanner', MiniAppIconSet::all(), 'the tile ships a glyph, not the fallback');

        // A registry that reports a problem with this module is a registry the launcher cannot
        // trust, so the assertion is about our own slug rather than the suite-wide count.
        $mine = array_values(array_filter(
            $registry->problems(),
            static fn (string $problem): bool => str_contains($problem, 'doc-scanner'),
        ));

        $this->assertSame([], $mine, implode("\n", $mine));

        $this->assertSame('doc-scanner', $registry->providerFor('doc-scanner.find')?->slug());
        $this->assertSame('doc-scanner', $registry->providerFor('doc-scanner.text')?->slug());
        $this->assertSame(['bills'], $registry->consumersOf('doc-scanner.text'));
    }

    public function test_the_scanner_publishes_its_edges_without_claiming_more(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $manifest = $this->getJson('/api/v1/mini-apps/manifest/doc-scanner')
            ->assertOk()
            ->assertJsonPath('data.slug', 'doc-scanner')
            ->assertJsonPath('data.financial', false)
            ->json('data');

        $this->assertSame(['doc-scanner.find', 'doc-scanner.text'], $manifest['provides']);
        $this->assertSame(['chat.share'], $manifest['consumes']);

        $rows = collect($this->getJson('/api/v1/mini-apps/capabilities')
            ->assertOk()
            ->json('data'))
            ->where('provider', 'doc-scanner')
            ->keyBy('capability');

        $this->assertSame(['doc-scanner.find', 'doc-scanner.text'], $rows->keys()->sort()->values()->all());

        foreach ($rows as $capability => $row) {
            $this->assertTrue((bool) $row['handled'], "[{$capability}] is published with no handler behind it.");
        }
    }

    public function test_the_web_mirror_carries_the_scanners_colour_glyph_and_words(): void
    {
        $js = (string) file_get_contents(public_path('web/app.js'));

        // MODULE_PALETTE is keyed by the camel-cased slug, so a missing key silently paints the
        // tile in the launcher's neutral blue instead of the scanner's sky.
        $this->assertMatchesRegularExpression(
            '/docScanner:\s*\''.preg_quote(self::COLOR, '/').'\'/i',
            $js,
            'MODULE_PALETTE must ship the scanner accent the server pins.'
        );
        $this->assertMatchesRegularExpression('/\n\s+scanner: \'[a-z_]+\',/', $js, 'MINI_APP_ICONS has no scanner glyph.');
        $this->assertMatchesRegularExpression('/\n\s+\'doc-scanner\': \'.+?\',/', $js, 'MINI_SERVICE_MYANMAR cannot search the scanner.');

        preg_match('/const MINI_HOME_INTENTS = \[(.*?)\n    \];/s', $js, $block);
        $this->assertNotEmpty($block[1] ?? '', 'Could not locate MINI_HOME_INTENTS in app.js.');
        $this->assertStringContainsString("'doc-scanner'", $block[1], 'no launcher intent group offers the scanner.');
    }

    public function test_the_client_config_and_the_board_ship_the_scanner(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $accents = $this->getJson('/api/v1/app/config')
            ->assertOk()
            ->json('data.mini_apps.accents');

        $this->assertSame(self::COLOR, strtoupper((string) $accents['doc-scanner']['color']));
        $this->assertSame(
            self::COLOR,
            strtoupper((string) MiniAppPalette::map()['doc-scanner']['color']),
            'the shipped accent is the pinned one, not a copy of it.'
        );

        Artisan::call('mini-apps:discover', ['--sync' => true]);

        $edges = MiniAppConnection::query()->where('provider_slug', 'doc-scanner')->get();

        $this->assertSame(
            ['doc-scanner.find', 'doc-scanner.text'],
            $edges->pluck('capability')->sort()->values()->all(),
            'declared edges only exist on the switch board after a sync.'
        );

        foreach ($edges as $edge) {
            $this->assertSame('bills', $edge->consumer_slug);
            $this->assertSame(MiniAppConnection::STATUS_ACTIVE, $edge->status);
        }
    }

    public function test_a_neighbour_finds_a_scan_and_reads_it_until_the_member_locks_it(): void
    {
        config()->set('atutu.docscan.premium_rank', 0);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $document = $this->scan($user, 'Electricity bill March', DocScanDocument::TYPE_BILL, 'Meter 45,300 kyat');

        $found = $this->postJson('/api/v1/mini-apps/bills/intents', [
            'capability' => 'doc-scanner.find',
            'payload' => ['q' => 'Electricity'],
        ])->assertOk();

        $this->assertSame('succeeded', $found->json('data.status'));
        $this->assertSame(1, (int) $found->json('data.data.count'));
        $this->assertSame('Electricity bill March', $found->json('data.data.documents.0.title'));
        $this->assertTrue((bool) $found->json('data.data.documents.0.has_text'));
        $this->assertFalse((bool) $found->json('data.data.documents.0.locked'));
        $this->assertArrayNotHasKey('processed_path', (array) $found->json('data.data.documents.0'), 'a search lists paper, never pixels');

        $read = $this->postJson('/api/v1/mini-apps/bills/intents', [
            'capability' => 'doc-scanner.text',
            'payload' => ['document_id' => (int) $document->id],
        ])->assertOk();

        $this->assertSame('succeeded', $read->json('data.status'));
        $this->assertSame(17, (int) $read->json('data.data.chars'));
        $this->assertStringContainsString('45,300', (string) $read->json('data.data.body'));
        $this->assertSame(DocScanDocument::OCR_DONE, $read->json('data.data.ocr_status'));

        // Locking is the member saying the content stays off screens — and a capability call
        // answers a screen, so the neighbour is refused while the row stays findable.
        $this->app->make(DocScanService::class)->setPasscode($document, '491729');

        $this->postJson('/api/v1/mini-apps/bills/intents', [
            'capability' => 'doc-scanner.text',
            'payload' => ['document_id' => (int) $document->id],
        ])
            ->assertForbidden()
            ->assertJsonPath('error.details.status', 'denied');

        $again = $this->postJson('/api/v1/mini-apps/bills/intents', [
            'capability' => 'doc-scanner.find',
            'payload' => ['q' => 'Electricity'],
        ])->assertOk();

        $this->assertTrue((bool) $again->json('data.data.documents.0.locked'));

        // Shop pays through the wallet but never declared the scanner, so the broker has no
        // licence for the call and logs the refusal instead of running it.
        $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'doc-scanner.find',
            'payload' => ['q' => 'Electricity'],
        ])->assertForbidden();

        $this->assertDatabaseHas('mini_app_intents', [
            'consumer_slug' => 'shop',
            'capability' => 'doc-scanner.find',
            'status' => 'denied',
        ]);
    }

    public function test_a_scan_that_is_not_the_callers_never_shows_to_a_neighbour(): void
    {
        $owner = User::factory()->create();
        $this->scan($owner, 'National Registration Card', DocScanDocument::TYPE_ID_CARD, '12/_ABC_123456');

        $caller = User::factory()->create();
        Sanctum::actingAs($caller);

        $empty = $this->postJson('/api/v1/mini-apps/bills/intents', [
            'capability' => 'doc-scanner.find',
            'payload' => ['q' => 'National'],
        ])->assertOk();

        $this->assertSame(0, (int) $empty->json('data.data.count'));

        // The identity card exists; it is simply not the caller's, and the answer says so with
        // a 404 rather than a 403 so the id itself is not a leakable fact.
        $this->postJson('/api/v1/mini-apps/bills/intents', [
            'capability' => 'doc-scanner.text',
            'payload' => ['document_id' => 1],
        ])
            ->assertStatus(404)
            ->assertJsonPath('error.details.status', 'failed');

        $this->postJson('/api/v1/mini-apps/bills/intents', [
            'capability' => 'doc-scanner.find',
            'payload' => ['q' => 'x'],
        ])->assertStatus(422);
    }

    /**
     * A scan whose text is already known, without running the image pipeline: this test is
     * about who may ask, and DocScanModuleTest is about what the pixels become. The page paths
     * follow the storage layout but no bytes are written, because neither capability opens a
     * file — a claim this suite would break loudly if it ever stopped being true.
     */
    private function scan(User $user, string $title, string $type, string $text): DocScanDocument
    {
        $service = $this->app->make(DocScanService::class);
        $document = $service->create($user, ['title' => $title, 'doc_type' => $type]);
        $folder = 'docscan/'.$user->id.'/'.$document->id;

        DocScanPage::query()->create([
            'document_id' => (int) $document->id,
            'position' => 1,
            'original_path' => $folder.'/original-1.jpg',
            'original_width' => 1200,
            'original_height' => 1600,
            'processed_path' => $folder.'/processed-1.jpg',
            'width' => 1100,
            'height' => 1500,
            'ocr_text' => $text,
            'ocr_at' => now(),
        ]);

        $service->syncCounts($document);
        $this->app->make(DocScanTextService::class)->rollUp($document, true);

        return $document->refresh();
    }
}
