<?php

namespace Tests\Feature;

use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Services\HarvestReviewer;
use App\Modules\Harvest\Services\HarvestRunner;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * What the platform reads for itself, and what it is not allowed to do with it.
 *
 * The spine has to hold three promises at once: a re-run must not bury a reviewer
 * in duplicates, nothing may reach a member without a decision, and a feed must
 * never reach a host or a column nobody chose. These tests are the spine, not the
 * screens — the admin panel runs the same two services.
 */
class HarvestPipelineTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Shaping by the assistant is a network call and a judgement, neither of
        // which belongs in a test of the spine: the same rows queue without it,
        // only with a lower confidence.
        config(['harvest.ai.enabled' => false]);

        $this->admin = User::factory()->admin()->create();
    }

    public function test_nothing_a_source_offers_is_public_until_an_admin_approves_it(): void
    {
        $this->fakeOverpass([$this->shopRow()]);

        $source = $this->overpassSource();

        $run = $this->runner()->run($source);

        $this->assertSame(1, $run->total('queued'));
        $this->assertSame(0, Business::query()->count(), 'A harvested row must not exist before an approval.');

        $item = HarvestItem::query()->sole();

        $this->assertSame(HarvestItem::STATUS_PENDING, $item->status);
        $this->assertSame(HarvestItem::ACTION_CREATE, $item->action);
        $this->assertSame('node/900100', $item->external_id);
        $this->assertSame('ODbL (OpenStreetMap)', $item->license);
        $this->assertSame('https://www.openstreetmap.org/node/900100', $item->source_url);
        $this->assertGreaterThanOrEqual(60, (int) $item->confidence);

        $result = $this->reviewer()->approve($item, $this->admin);

        $this->assertTrue($result->wasCreated());

        $business = Business::query()->sole();

        $this->assertSame('Shwe Oung Minn Delicatessen', $business->name);
        // `Mo-Su 10:00-21:30` is what the map says; the app keeps a per-day shape so
        // a member can ask "open right now". A seven-day range fills seven days.
        $this->assertSame('10:00-21:30', $business->opening_hours['mon']);
        $this->assertSame('10:00-21:30', $business->opening_hours['sun']);
        // The digits the hub dials, not the spacing the map tag happened to use.
        $this->assertSame('95977295555', $this->storedPhone());
        $this->assertSame('https://www.openstreetmap.org/node/900100', $business->source_url);
        $this->assertNotNull($business->last_verified_at);
        $this->assertNotEmpty($business->slug);

        $item->refresh();

        $this->assertSame(HarvestItem::STATUS_APPROVED, $item->status);
        $this->assertSame($business->id, (int) $item->auditable_id);
        $this->assertSame($this->admin->id, (int) $item->reviewed_by);
        $this->assertTrue(AuditLog::query()->where('action', 'admin.harvest_approved')->exists());
    }

    public function test_a_row_the_source_cannot_describe_queues_nothing(): void
    {
        // A way with no name and no shop tag is a coordinate, not a business: queueing
        // it would only teach an admin to click Approve without reading.
        $this->fakeOverpass([['type' => 'way', 'id' => 900101, 'tags' => ['highway' => 'residential']]]);

        $run = $this->runner()->run($this->overpassSource());

        $this->assertSame(1, $run->total('fetched'));
        $this->assertSame(1, $run->total('unreadable'));
        $this->assertSame(0, $run->total('queued'));
        $this->assertSame(0, HarvestItem::query()->count());
    }

    public function test_reading_the_same_source_twice_queues_nothing(): void
    {
        $this->fakeOverpass([$this->shopRow()]);

        $source = $this->overpassSource();

        $this->runner()->run($source);

        $run = $this->runner()->run($source);

        $this->assertSame(1, $run->total('unchanged'));
        $this->assertSame(0, $run->total('queued'));
        $this->assertSame(1, HarvestItem::query()->count());
        $this->assertSame(HarvestSource::RUN_OK, $source->refresh()->last_status);
        $this->assertNotNull($source->last_run_at);
    }

    public function test_a_moved_phone_returns_to_the_queue_instead_of_moving_itself(): void
    {
        $this->fakeOverpass([$this->shopRow()]);

        $source = $this->overpassSource();

        $this->runner()->run($source);
        $this->reviewer()->approve(HarvestItem::query()->sole(), $this->admin);

        $changed = $this->shopRow();
        $changed['tags']['phone'] = '+95 9 772 955 00';
        $this->fakeOverpass([$changed]);

        $run = $this->runner()->run($source);

        $this->assertSame(1, $run->total('queued'), $run->describe());

        $proposal = HarvestItem::query()->pending()->sole();

        $this->assertSame(HarvestItem::ACTION_UPDATE, $proposal->action);
        $this->assertSame(Business::query()->value('id'), $proposal->existing_id);
        // An update is a question, not an edit: the listing still says what the
        // last approval wrote until somebody answers.
        $this->assertSame('95977295555', $this->storedPhone());

        $this->reviewer()->approve($proposal, $this->admin);

        $this->assertSame('95977295500', $this->storedPhone());
    }

    public function test_a_fresher_offer_retires_the_proposal_still_waiting(): void
    {
        $this->fakeOverpass([$this->shopRow()]);

        $source = $this->overpassSource();

        $this->runner()->run($source);

        $changed = $this->shopRow();
        $changed['tags']['phone'] = '+95 9 772 955 00';
        $this->fakeOverpass([$changed]);

        $this->runner()->run($source);

        $this->assertSame(2, HarvestItem::query()->count());
        // One thing, one question: the stale offer is retired rather than left for
        // a reviewer to approve by mistake.
        $this->assertSame(1, HarvestItem::query()->pending()->count());
        $this->assertSame(
            HarvestItem::STATUS_SKIPPED,
            HarvestItem::query()->orderBy('id')->value('status'),
        );

        $proposal = HarvestItem::query()->pending()->sole();

        $this->assertSame(HarvestItem::ACTION_CREATE, $proposal->action);
        $this->assertStringContainsString('newer harvest', (string) HarvestItem::query()->orderBy('id')->value('message'));
        $this->assertSame(0, Business::query()->count());
    }

    public function test_a_trusted_feed_moves_a_published_row_and_a_frozen_one_does_not(): void
    {
        $this->fakeOverpass([$this->shopRow()]);

        $trusted = $this->overpassSource('Trusted', HarvestSource::ON_CHANGE_AUTO);

        $this->runner()->run($trusted);
        $this->reviewer()->approve(HarvestItem::query()->sole(), $this->admin);

        $changed = $this->shopRow();
        $changed['tags']['phone'] = '+95 9 555 0000';
        $this->fakeOverpass([$changed]);

        $run = $this->runner()->run($trusted);

        $this->assertSame(1, $run->total('published'), $run->describe());
        $this->assertSame('9595550000', $this->storedPhone());
        $this->assertSame(HarvestSource::RUN_OK, $trusted->refresh()->last_status);
        // The automatic write is recorded as such, because nobody clicked.
        $this->assertTrue(AuditLog::query()->where('action', 'admin.harvest_auto_published')->exists());

        // A source told to keep what is published cannot move it, however fresh
        // the feed is — that is the whole point of the setting.
        $frozen = $this->overpassSource('Frozen', HarvestSource::ON_CHANGE_IGNORE);

        $changedAgain = $this->shopRow();
        $changedAgain['tags']['phone'] = '+95 9 111 2222';
        $this->fakeOverpass([$changedAgain]);

        $run = $this->runner()->run($frozen);

        $this->assertSame(1, $run->total('ignored'), $run->describe());
        $this->assertSame(0, $run->total('queued'));
        $this->assertSame('9595550000', $this->storedPhone());
    }

    public function test_a_source_naming_an_unlisted_host_never_sends_a_request(): void
    {
        Http::fake();

        $source = HarvestSource::query()->create([
            'slug' => 'somewhere-nobody-vetted',
            'name' => 'Somewhere nobody vetted',
            'target' => 'businesses',
            'kind' => HarvestSource::KIND_JSON,
            'url' => 'https://feed-that-is-not-allow-listed.example/businesses.json',
            'hosts' => null,
            'on_change' => HarvestSource::ON_CHANGE_APPROVE,
            'review_required' => true,
            'max_items' => 20,
            'schedule' => HarvestSource::SCHEDULE_DAILY,
            'enabled' => true,
        ]);

        $run = $this->runner()->run($source);

        // The host check runs before the socket opens, so there is no request to
        // disallow after the fact.
        Http::assertNothingSent();

        $this->assertFalse($run->succeeded());
        $this->assertStringContainsString('is not allowed', (string) $source->refresh()->last_error);
        $this->assertSame(HarvestSource::RUN_FAILED, $source->last_status);
        $this->assertSame(0, HarvestItem::query()->count());
    }

    public function test_a_word_the_team_already_curates_is_left_as_it_is(): void
    {
        DictionaryEntry::query()->create([
            'word' => 'mingalabar',
            'myanmar' => 'မင်္ဂလာပါ',
            'myanmar_search' => 'မင်္ဂလာပါ hello',
            'definition' => 'Atutu\'s own greeting, written by the team.',
            'source' => 'atutu',
            'source_ref' => 'atutu-mingalabar',
            'is_curated' => true,
        ]);

        $item = $this->queueItem([
            'target' => 'dictionary',
            'external_id' => 'wiktionary:mingalabar',
            'title' => 'mingalabar',
            'payload' => [
                'word' => 'mingalabar',
                'myanmar' => 'မင်္ဂလာပါ',
                'definition' => 'A greeting borrowed from Burmese.',
                'source' => 'wiktionary',
                'source_ref' => 'en-1234',
            ],
        ]);

        $result = $this->reviewer()->approve($item, $this->admin);

        $this->assertTrue($result->wasSkipped());
        $this->assertSame(1, DictionaryEntry::query()->count());
        $this->assertStringContainsString('written by the team', (string) DictionaryEntry::query()->sole()->definition);
        $this->assertSame(HarvestItem::STATUS_APPROVED, $item->refresh()->status);
        $this->assertStringContainsString('curates', (string) $item->message);
    }

    public function test_a_price_for_a_commodity_nobody_categorised_is_refused_loudly(): void
    {
        $item = $this->queueItem([
            'target' => 'market_prices',
            'external_id' => 'price/dragon-fruit-yangon-2026-11-20',
            'title' => 'Dragon fruit · 3000 Kyats/viss',
            'payload' => [
                'item_name' => 'Dragon fruit',
                'item_unit' => 'viss',
                'create_item' => true,
                'category_name' => 'Fruits that do not exist here',
                'region' => 'yangon',
                'price' => 3000,
                'recorded_on' => '2026-11-20',
            ],
        ]);

        try {
            $this->reviewer()->approve($item, $this->admin);
            $this->fail('A commodity without a category must not be invented by a feed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('categor', $exception->getMessage());
        }

        $this->assertSame(0, MarketPriceQuote::query()->count());
        $this->assertSame(0, MarketPriceItem::query()->where('name', 'Dragon fruit')->count());
        // Refused, not silently skipped: the proposal stays so the operator can
        // make the commodity once and approve the same row again.
        $this->assertSame(HarvestItem::STATUS_PENDING, $item->refresh()->status);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function queueItem(array $overrides): HarvestItem
    {
        $source = HarvestSource::query()->create([
            'slug' => 'manual-'.Str::lower(Str::random(6)),
            'name' => 'Manual proposal',
            'target' => $overrides['target'],
            'kind' => HarvestSource::KIND_JSON,
            'url' => 'https://example.org/feed.json',
            'hosts' => ['example.org'],
            'on_change' => HarvestSource::ON_CHANGE_APPROVE,
            'review_required' => true,
            'max_items' => 10,
            'schedule' => HarvestSource::SCHEDULE_DAILY,
            'enabled' => true,
        ]);

        return HarvestItem::query()->create([
            'harvest_source_id' => $source->id,
            'target' => $overrides['target'],
            'external_id' => $overrides['external_id'],
            'fingerprint' => 'test-'.Str::random(12),
            'action' => HarvestItem::ACTION_CREATE,
            'title' => $overrides['title'],
            'summary' => null,
            'payload' => $overrides['payload'],
            'raw' => $overrides['payload'],
            'confidence' => 80,
            'status' => HarvestItem::STATUS_PENDING,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function shopRow(): array
    {
        return [
            'type' => 'node',
            'id' => 900100,
            'lat' => 16.8712,
            'lon' => 96.1966,
            'tags' => [
                'name' => 'Shwe Oung Minn Delicatessen',
                'amenity' => 'restaurant',
                'phone' => '+95 9 772 95555',
                'opening_hours' => 'Mo-Su 10:00-21:30',
                'addr:street' => 'Kawmu Road',
                'addr:city' => 'Yangon',
                'cuisine' => 'myanmar',
            ],
        ];
    }

    private function overpassSource(
        string $name = 'Yangon shops',
        string $onChange = HarvestSource::ON_CHANGE_APPROVE,
    ): HarvestSource {
        return HarvestSource::query()->create([
            'slug' => 'osm-'.Str::slug($name).'-'.Str::lower(Str::random(5)),
            'name' => $name,
            'target' => 'businesses',
            'kind' => HarvestSource::KIND_OVERPASS,
            'query' => '[out:json];nwr["amenity"="restaurant"](area["name:en"="Yangon Region"]);out center;',
            'on_change' => $onChange,
            'review_required' => true,
            'max_items' => 50,
            'schedule' => HarvestSource::SCHEDULE_DAILY,
            'enabled' => true,
        ]);
    }

    /**
     * What Overpass answers right now, so one stub can serve a feed that moves.
     *
     * @var list<array<string, mixed>>
     */
    private array $overpassElements = [];

    private bool $overpassStubbed = false;

    /**
     * @param  list<array<string, mixed>>  $elements
     */
    private function fakeOverpass(array $elements): void
    {
        $this->overpassElements = $elements;

        if ($this->overpassStubbed) {
            return;
        }

        // Registered once: a second `Http::fake()` merges another stub and the
        // first match wins, so re-stubbing would keep serving the old response.
        $this->overpassStubbed = true;

        Http::fake([
            'overpass-api.de/*' => fn () => Http::response(['elements' => $this->overpassElements], 200),
        ]);
    }

    /**
     * The phone as the directory now holds it, digits only.
     */
    private function storedPhone(): string
    {
        $raw = (string) Business::query()->sole()->phone;

        return preg_replace('/\D/', '', $raw) ?? '';
    }

    private function runner(): HarvestRunner
    {
        return app(HarvestRunner::class);
    }

    private function reviewer(): HarvestReviewer
    {
        return app(HarvestReviewer::class);
    }
}
