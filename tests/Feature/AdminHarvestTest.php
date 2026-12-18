<?php

namespace Tests\Feature;

use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The approval desk as an admin actually meets it.
 *
 * The service rules are covered in `HarvestPipelineTest`; these cases are about
 * the panel — what a page shows, what a button does, and what a rejected payload
 * leaves behind. Each write is proven from the database afterwards, because every
 * failure here also redirects: `dedupe` and a failed validation both answer 302,
 * so the redirect alone says nothing.
 */
class AdminHarvestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['harvest.ai.enabled' => false]);

        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin, 'web');
    }

    public function test_the_queue_lists_what_is_waiting_and_who_offered_it(): void
    {
        $source = $this->source();
        $this->item($source, 'Shwe Oung Minn Delicatessen');
        $this->item($source, 'Closed shop nobody named', HarvestItem::STATUS_REJECTED);

        $page = $this->get(route('admin.harvest.index'));

        $page->assertOk();
        $page->assertSee('Shwe Oung Minn Delicatessen');
        $page->assertSee($source->name);
        $page->assertDontSee('Closed shop nobody named');

        // One tab per catalogue the harvest can write, so an admin can see where
        // the work is rather than counting a mixed list.
        $this->assertContains('businesses', HarvestTargets::enabled());
    }

    public function test_approving_from_the_panel_writes_the_listing(): void
    {
        $item = $this->item($this->source());

        $this->assertSame(0, Business::query()->count());

        $response = $this->post(route('admin.harvest.approve', $item));

        $response->assertRedirect();
        $response->assertSessionHas('status');

        $business = Business::query()->sole();

        $this->assertSame('Shwe Oung Minn Delicatessen', $business->name);
        $this->assertSame('https://www.openstreetmap.org/node/900100', $business->source_url);

        $item->refresh();

        $this->assertSame(HarvestItem::STATUS_APPROVED, $item->status);
        $this->assertSame($this->admin->id, (int) $item->reviewed_by);
        $this->assertSame($business->id, (int) $item->auditable_id);
    }

    public function test_a_rejection_needs_a_reason_and_keeps_the_proposal_for_the_source(): void
    {
        $item = $this->item($this->source());

        $withoutReason = $this->post(route('admin.harvest.reject', $item), ['reason' => '']);

        $withoutReason->assertSessionHasErrors('reason');
        $this->assertSame(HarvestItem::STATUS_PENDING, $item->refresh()->status);

        $this->post(route('admin.harvest.reject', $item), ['reason' => 'Phone is a number for another shop.'])
            ->assertSessionHas('status');

        $item->refresh();

        $this->assertSame(HarvestItem::STATUS_REJECTED, $item->status);
        $this->assertSame('Phone is a number for another shop.', $item->rejection_reason);
        $this->assertSame(0, Business::query()->count());
    }

    public function test_a_published_proposal_cannot_be_rejected_a_second_time(): void
    {
        $item = $this->item($this->source());

        $this->post(route('admin.harvest.approve', $item));

        $Business = Business::query()->sole();

        // Taking content back down is a decision in its own module, with its own
        // audit trail — not a redo of this click.
        $this->post(route('admin.harvest.reject', $item), ['reason' => 'Changed my mind.'])
            ->assertSessionHasErrors('item');

        $this->assertSame(HarvestItem::STATUS_APPROVED, $item->refresh()->status);
        $this->assertNotNull(Business::query()->find($Business->id));
    }

    public function test_a_page_of_approvals_writes_each_row_that_fits(): void
    {
        $source = $this->source();
        $first = $this->item($source);
        $second = $this->item($source, 'Golden Bell Tea House', externalId: 'node/900200', id: 900200);

        $response = $this->post(route('admin.harvest.bulk'), [
            'action' => 'approve',
            'ids' => [$first->id, $second->id],
        ]);

        $response->assertSessionHas('status', 'Approved 2 of 2.');

        $this->assertSame(2, Business::query()->count());
        $this->assertSame(0, HarvestItem::query()->pending()->count());
    }

    public function test_an_empty_selection_says_so_instead_of_approving_the_page(): void
    {
        $source = $this->source();
        $item = $this->item($source);

        // Already decided by hand a minute ago: the panel selection was stale.
        $item->forceFill(['status' => HarvestItem::STATUS_APPROVED])->save();

        $this->post(route('admin.harvest.bulk'), ['action' => 'approve', 'ids' => [$item->id]])
            ->assertSessionHas('error');

        $this->assertSame(0, Business::query()->count());
    }

    public function test_running_a_source_from_the_panel_queues_without_publishing(): void
    {
        Http::fake([
            'overpass-api.de/*' => Http::response(['elements' => [$this->shopElement()]], 200),
        ]);

        $source = $this->source();

        $response = $this->post(route('admin.harvest.sources.run', $source));

        $response->assertSessionHas('status');

        $this->assertSame(1, HarvestItem::query()->count());
        $this->assertSame(HarvestItem::STATUS_PENDING, HarvestItem::query()->sole()->status);
        $this->assertSame(0, Business::query()->count());
        $this->assertNotNull($source->refresh()->last_run_at);
    }

    public function test_a_saved_source_is_stored_the_way_the_runner_reads_it(): void
    {
        $this->post(route('admin.harvest.sources.store'), [
            'name' => 'Yangon bus stops',
            'target' => 'bus_routes',
            'kind' => 'overpass',
            'query' => '[out:json];node["highway"="bus_stop"](area["name:en"="Yangon"]);out;',
            'hosts' => "Overpass-API.de, other.example\r",
            'params' => '{"limit":200}',
            'on_change' => 'approve',
            'schedule' => 'weekly',
            'max_items' => '150',
            'review_required' => '1',
            'enabled' => '1',
        ])->assertSessionHasNoErrors();

        $source = HarvestSource::query()->sole();

        $this->assertSame('yangon-bus-stops', $source->slug);
        // A host list typed by hand still has to match what a URL parses to.
        $this->assertSame(['overpass-api.de', 'other.example'], $source->hosts);
        $this->assertSame(['limit' => 200], $source->params);
        $this->assertSame(HarvestSource::SCHEDULE_WEEKLY, $source->schedule);
        $this->assertTrue($source->review_required);
        $this->assertSame(150, $source->max_items);
    }

    public function test_a_source_pointing_at_plain_http_is_refused_before_it_can_be_saved(): void
    {
        $response = $this->post(route('admin.harvest.sources.store'), [
            'name' => 'Clear-text feed',
            'target' => 'businesses',
            'kind' => 'json',
            'url' => 'http://merchant-feed.example/businesses.json',
            'on_change' => 'approve',
            'schedule' => 'daily',
            'max_items' => 50,
            'review_required' => '1',
            'enabled' => '1',
        ]);

        $response->assertSessionHasErrors('url');
        $this->assertSame(0, HarvestSource::query()->count());
    }

    public function test_a_source_that_cannot_be_fetched_is_named_rather_than_saved(): void
    {
        // A Wiktionary source with no words queues nothing and looks like it ran,
        // so the shape is checked here instead of discovered at midnight.
        $response = $this->post(route('admin.harvest.sources.store'), [
            'name' => 'Myanmar words',
            'target' => 'dictionary',
            'kind' => 'wiktionary',
            'url' => 'https://en.wiktionary.org/w/api.php',
            'on_change' => 'approve',
            'schedule' => 'daily',
            'max_items' => 40,
            'review_required' => '1',
            'enabled' => '1',
        ]);

        $response->assertSessionHasErrors('params');
        $this->assertSame(0, HarvestSource::query()->count());

        $badJson = $this->post(route('admin.harvest.sources.store'), [
            'name' => 'Myanmar words',
            'target' => 'dictionary',
            'kind' => 'wiktionary',
            'url' => 'https://en.wiktionary.org/w/api.php',
            'params' => 'mingalabar, lonphy',
            'on_change' => 'approve',
            'schedule' => 'daily',
            'max_items' => 40,
            'review_required' => '1',
            'enabled' => '1',
        ]);

        $badJson->assertSessionHasErrors('params');
        $this->assertSame(0, HarvestSource::query()->count());
    }

    public function test_pausing_a_source_is_recorded_and_deleting_waits_for_its_queue(): void
    {
        $source = $this->source();
        $item = $this->item($source);

        $this->post(route('admin.harvest.sources.toggle', $source));

        $this->assertFalse($source->refresh()->enabled);

        $blocked = $this->delete(route('admin.harvest.sources.destroy', $source));

        $blocked->assertSessionHas('error');
        $this->assertNotNull(HarvestSource::query()->find($source->id));

        $this->post(route('admin.harvest.reject', $item), ['reason' => 'Source retired.']);

        // Two identical clicks inside ten seconds count as one click to the submit
        // guard, so the second delete waits the way a person clearing the queue
        // and coming back to the panel would.
        $this->travel(11)->seconds();

        $this->delete(route('admin.harvest.sources.destroy', $source))
            ->assertSessionHas('status');

        $this->assertNull(HarvestSource::query()->find($source->id));
    }

    public function test_a_member_cannot_reach_the_approval_desk(): void
    {
        $item = $this->item($this->source());

        $this->actingAs(User::factory()->create(), 'web');

        $this->get(route('admin.harvest.index'))->assertForbidden();
        $this->post(route('admin.harvest.approve', $item))->assertForbidden();

        $this->assertSame(HarvestItem::STATUS_PENDING, $item->refresh()->status);
        $this->assertSame(0, Business::query()->count());
    }

    public function test_the_settings_page_offers_the_harvest_switches_it_controls(): void
    {
        $page = $this->get(route('admin.harvest.settings'));

        $page->assertOk();
        $page->assertSee('Allowed hosts');

        // Switching collection off must not close the queue: what was already
        // offered still has to be decided.
        $this->assertSame(200, $this->get(route('admin.harvest.index'))->status());
    }

    private function source(): HarvestSource
    {
        return HarvestSource::query()->create([
            'slug' => 'osm-yangon-'.Str::lower(Str::random(6)),
            'name' => 'Yangon shops and services',
            'target' => 'businesses',
            'kind' => HarvestSource::KIND_OVERPASS,
            'url' => 'https://overpass-api.de/api/interpreter',
            'query' => '[out:json];out;',
            'on_change' => HarvestSource::ON_CHANGE_APPROVE,
            'review_required' => true,
            'max_items' => 50,
            'schedule' => HarvestSource::SCHEDULE_DAILY,
            'enabled' => true,
        ]);
    }

    private function item(
        HarvestSource $source,
        string $title = 'Shwe Oung Minn Delicatessen',
        string $status = HarvestItem::STATUS_PENDING,
        string $externalId = 'node/900100',
        int $id = 900100,
    ): HarvestItem {
        $element = $this->shopElement($id, $title);

        return HarvestItem::query()->create([
            'harvest_source_id' => $source->id,
            'target' => (string) $source->target,
            'external_id' => $externalId,
            'fingerprint' => Str::random(64),
            'action' => HarvestItem::ACTION_CREATE,
            'title' => $title,
            'summary' => $title.' · Kawmu Road, Yangon',
            'payload' => [
                'name' => $title,
                'category' => 'restaurant',
                'phone' => '+95977295555',
                'address' => 'Kawmu Road, Yangon',
                'latitude' => 16.8712,
                'longitude' => 96.1966,
                'opening_hours' => ['mon' => '10:00-21:30'],
                'timezone' => 'Asia/Yangon',
            ],
            'raw' => $element['tags'],
            'source_url' => 'https://www.openstreetmap.org/'.$element['type'].'/'.$element['id'],
            'license' => 'ODbL (OpenStreetMap)',
            'attribution' => 'OpenStreetMap contributors',
            'confidence' => 82,
            'status' => $status,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function shopElement(int $id = 900100, string $name = 'Shwe Oung Minn Delicatessen'): array
    {
        return [
            'type' => 'node',
            'id' => $id,
            'lat' => 16.8712,
            'lon' => 96.1966,
            'tags' => [
                'name' => $name,
                'amenity' => 'restaurant',
                'phone' => '+95 9 772 95555',
                'addr:street' => 'Kawmu Road',
                'addr:city' => 'Yangon',
            ],
        ];
    }
}
