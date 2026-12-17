<?php

namespace Tests\Feature;

use App\Modules\GrabIT\Contracts\ByteStream;
use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\GrabIT\Models\GrabitLink;
use App\Modules\GrabIT\Services\GrabEngine;
use App\Modules\GrabIT\Services\GrabQueue;
use App\Modules\GrabIT\Support\SourceRegistry;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeGrabByteStream;
use Tests\Support\FakeGrabSource;
use Tests\TestCase;

/**
 * Paste, queue, pump, file.
 *
 * GrabIT is the module that opens a socket to somebody else's server because a member
 * asked it to, and keeps what comes back, so these tests carry three weights: text a
 * member typed may never be aimed at a private address, a number a member asks for is
 * a wish rather than a permission, and the bytes a pass stopped short of are still
 * there when the next pass comes for them. That last one is only testable against a
 * host that answers from memory, which is what the two doubles below are.
 */
class GrabitTest extends TestCase
{
    use RefreshDatabase;

    private FakeGrabSource $site;

    private FakeGrabByteStream $stream;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('grabit.disk', 'local'));
    }

    public function test_a_paste_becomes_a_card_without_a_request_leaving_the_box(): void
    {
        $this->fakeSite();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/grabit/links', ['url' => 'https://paste.test/lesson-1', 'source' => 'chat'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.url', 'https://paste.test/lesson-1')
            // The card names the host the bytes come from, not the page that was pasted.
            ->assertJsonPath('data.host', 'cdn.test')
            ->assertJsonPath('data.source', 'chat')
            ->assertJsonPath('data.title', 'Lesson 1.pdf')
            ->assertJsonPath('data.file.ext', 'pdf')
            ->assertJsonPath('data.file.bytes', 4096)
            ->assertJsonPath('data.kind.key', 'pdf')
            ->assertJsonPath('data.qualities.0.label', 'Source')
            ->assertJsonPath('data.error', null);

        $this->assertSame(1, $this->site->resolves);
        $this->assertSame(1, GrabitLink::query()->count());
    }

    public function test_text_that_could_never_be_an_address_is_refused_before_a_row_exists(): void
    {
        $this->fakeSite();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/grabit/links', [])->assertStatus(422)->assertJsonPath('error.code', 'validation_error');
        $this->postJson('/api/v1/grabit/links', ['url' => '  '])->assertStatus(422)->assertJsonPath('error.code', 'validation_error');
        $this->postJson('/api/v1/grabit/links', ['url' => 'https://'])->assertStatus(422)->assertJsonPath('error.code', 'bad_url');
        $this->postJson('/api/v1/grabit/links', ['url' => 'ftp://paste.test/lesson-1'])->assertStatus(422)->assertJsonPath('error.code', 'bad_url');
        $this->postJson('/api/v1/grabit/links', ['url' => 'https://paste.test/'.str_repeat('x', 1200)])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error');

        $this->assertSame(0, GrabitLink::query()->count());
        $this->assertSame(0, $this->site->resolves);
    }

    public function test_an_address_inside_the_private_network_is_recorded_as_a_refusal(): void
    {
        Sanctum::actingAs(User::factory()->create());

        // The real resolver chain runs here, which is the point: the guard has to stop
        // it before a socket opens, and the member still gets a row explaining why.
        $this->postJson('/api/v1/grabit/links', ['url' => 'http://127.0.0.1:8080/report.pdf'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'error')
            ->assertJsonPath('data.error.code', 'private_host')
            ->assertJsonPath('data.error.hint', 'Links to a router, a local server or a cloud metadata address cannot be grabbed.')
            ->assertJsonPath('data.attempts', 1);

        $this->postJson('/api/v1/grabit/links', ['url' => 'http://169.254.169.254/latest/meta-data'])
            ->assertCreated()
            ->assertJsonPath('data.error.code', 'private_host');

        $this->assertSame(2, GrabitLink::query()->where('status', 'error')->count());
    }

    public function test_a_host_an_operator_blocked_is_refused_whatever_the_dns_says(): void
    {
        config(['grabit.blocked_hosts' => ['evil.example']]);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/grabit/links', ['url' => 'https://evil.example/whatever.pdf'])
            ->assertCreated()
            ->assertJsonPath('data.error.code', 'blocked_host');

        $this->assertSame('error', (string) GrabitLink::query()->value('status'));
    }

    public function test_a_second_paste_of_the_same_link_answers_from_the_record(): void
    {
        $this->fakeSite();
        Sanctum::actingAs(User::factory()->create());

        $first = $this->postJson('/api/v1/grabit/links', ['url' => 'https://paste.test/lesson-1'])->assertCreated();
        $second = $this->postJson('/api/v1/grabit/links', ['url' => 'https://paste.test/lesson-1'])->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, $this->site->resolves);
        $this->assertSame(1, GrabitLink::query()->count());
    }

    public function test_a_paste_that_failed_can_be_asked_again_and_says_so_twice(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $link = $this->postJson('/api/v1/grabit/links', ['url' => 'http://127.0.0.1/report.pdf'])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/grabit/links/'.$link.'/retry')
            ->assertOk()
            ->assertJsonPath('data.status', 'error')
            ->assertJsonPath('data.error.code', 'private_host')
            ->assertJsonPath('data.attempts', 2);
    }

    public function test_the_history_is_the_members_own_and_newest_first(): void
    {
        $this->fakeSite();
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $this->getJson('/api/v1/grabit/links')->assertUnauthorized();

        Sanctum::actingAs($owner);
        $first = $this->postJson('/api/v1/grabit/links', ['url' => 'https://paste.test/one'])->json('data.id');
        $second = $this->postJson('/api/v1/grabit/links', ['url' => 'https://paste.test/two'])->json('data.id');

        $list = $this->getJson('/api/v1/grabit/links?status=ready&per_page=10')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.per_page', 10)
            ->json('data');

        $this->assertSame([(int) $second, (int) $first], array_column($list, 'id'));

        $this->getJson('/api/v1/grabit/links?q=two')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/grabit/links?status=nope')->assertStatus(422)->assertJsonPath('error.code', 'validation_error');

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/grabit/links')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/grabit/links/'.$first)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found')
            ->assertJsonPath('error.message', 'That link is not in your history.');
    }

    public function test_one_tap_starts_one_transfer_and_a_second_tap_returns_it(): void
    {
        $this->fakeSite(size: 8192);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $link = $this->postJson('/api/v1/grabit/links', ['url' => 'https://paste.test/lesson-1'])->json('data.id');

        $tap = $this->postJson('/api/v1/grabit/grabs', ['link_id' => $link, 'quality' => '720', 'slices' => 3]);
        $tap->assertCreated()
            ->assertJsonPath('data.0.status', 'queued')
            ->assertJsonPath('data.0.bytes_total', 8192)
            ->assertJsonPath('data.0.slices', 3)
            ->assertJsonPath('data.0.filename', 'Lesson 1.pdf')
            ->assertJsonPath('data.0.max_bytes', 1056768);

        $this->postJson('/api/v1/grabit/grabs', ['link_id' => $link, 'quality' => '720'])
            ->assertCreated()
            ->assertJsonPath('data.0.id', $tap->json('data.0.id'));

        $this->assertSame(1, GrabitGrab::query()->count());
        $this->assertSame(2, $this->site->resolves);
        $this->assertSame('queued', (string) GrabitLink::query()->value('status'));
    }

    public function test_the_queue_screen_carries_the_members_own_numbers(): void
    {
        $this->fakeSite();
        $user = User::factory()->create();
        $grab = $this->start($user, $this->paste($user)->json('data.id'));

        $this->getJson('/api/v1/grabit/grabs?status=active')
            ->assertOk()
            ->assertJsonPath('data.0.id', $grab)
            ->assertJsonPath('data.0.state', 'Queued')
            ->assertJsonPath('data.0.tone', 'grey')
            ->assertJsonPath('data.0.bytes_left', 4096)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.stats.running', 1)
            ->assertJsonPath('meta.stats.jobs_today', 1)
            ->assertJsonPath('meta.stats.allowance.daily_jobs', 60)
            ->assertJsonPath('meta.stats.folder', 'My downloads');

        $this->getJson('/api/v1/grabit/grabs?status=finished')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_the_daily_allowance_is_a_wall_the_member_cannot_ask_past(): void
    {
        $this->fakeSite();
        config(['grabit.quota.daily_jobs' => 1]);
        $user = User::factory()->create();
        $link = $this->paste($user)->json('data.id');
        $this->start($user, $link, ['quality' => '720']);

        $this->postJson('/api/v1/grabit/grabs', ['link_id' => $link, 'quality' => '1080'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'quota')
            ->assertJsonPath('error.details.retryable', true)
            ->assertJsonPath('error.details.link_id', $link);

        $this->assertSame(1, GrabitGrab::query()->count());
    }

    public function test_cancel_stops_a_row_and_retry_wipes_what_the_site_said(): void
    {
        $this->fakeSite();
        $user = User::factory()->create();
        $grab = $this->start($user, $this->paste($user)->json('data.id'));

        $this->postJson('/api/v1/grabit/grabs/'.$grab.'/cancel')
            ->assertOk()
            ->assertJsonPath('meta.stopped', true)
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.error.code', 'canceled');

        $this->postJson('/api/v1/grabit/grabs/'.$grab.'/retry')
            ->assertOk()
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.attempts', 0);

        $row = GrabitGrab::query()->findOrFail($grab);
        $this->assertNull($row->stream_url);
        $this->assertNotNull($row->part_path);

        $this->postJson('/api/v1/grabit/grabs/'.$grab.'/retry')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonPath('error.details.grab.0', 'Only a download that stopped can be started again.');
    }

    public function test_no_door_leads_to_another_members_copy(): void
    {
        $this->fakeSite();
        $owner = User::factory()->create();
        $thief = User::factory()->create();

        $link = $this->paste($owner)->json('data.id');
        $grab = $this->start($owner, $link);

        Sanctum::actingAs($thief);
        $this->getJson('/api/v1/grabit/grabs/'.$grab)->assertNotFound();
        $this->getJson('/api/v1/grabit/grabs/'.$grab.'/file')->assertNotFound();
        $this->postJson('/api/v1/grabit/grabs/'.$grab.'/cancel')->assertNotFound();
        $this->postJson('/api/v1/grabit/grabs/'.$grab.'/purge')->assertNotFound();
        $this->deleteJson('/api/v1/grabit/grabs/'.$grab)->assertNotFound();
        $this->getJson('/api/v1/grabit/links/'.$link)->assertNotFound();
        $this->postJson('/api/v1/grabit/grabs', ['link_id' => $link])->assertNotFound();
        $this->getJson('/api/v1/grabit/grabs')->assertOk()->assertJsonPath('meta.total', 0);

        $this->assertSame(1, GrabitGrab::query()->count());
    }

    public function test_a_finished_copy_is_the_members_own_until_they_throw_it_away(): void
    {
        $this->fakeSite(size: 4096);
        $user = User::factory()->create();
        $grab = $this->start($user, $this->paste($user)->json('data.id'));
        $this->engine()->pump(GrabitGrab::query()->findOrFail($grab));

        $row = GrabitGrab::query()->findOrFail($grab);
        $this->assertSame('done', (string) $row->status);
        $this->assertSame($this->stream->payload, Storage::disk('local')->get((string) $row->path));

        $download = (string) $this->getJson('/api/v1/grabit/grabs/'.$grab)
            ->assertOk()
            ->assertJsonPath('data.file_exists', true)
            ->assertJsonPath('data.progress', 100)
            ->assertJsonStructure(['data' => ['download_url']])
            ->json('data.download_url');

        // The copy is never public: the address names this member's own file and
        // carries an expiry of its own.
        $this->assertStringContainsString('Lesson 1.pdf', rawurldecode($download));
        $this->assertStringContainsString('expiration=', $download);

        $this->get('/api/v1/grabit/grabs/'.$grab.'/file')
            ->assertOk()
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get('/api/v1/grabit/grabs/'.$grab.'/file', ['Range' => 'bytes=0-9'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-9/4096');

        $this->postJson('/api/v1/grabit/grabs/'.$grab.'/purge')
            ->assertOk()
            ->assertJsonPath('meta.purged', true)
            ->assertJsonPath('data.status', 'purged')
            ->assertJsonPath('data.file_exists', false);

        Storage::disk('local')->assertMissing((string) $row->path);

        $this->get('/api/v1/grabit/grabs/'.$grab.'/file')
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'gone');
    }

    public function test_a_link_is_not_thrown_away_while_one_of_its_files_is_still_running(): void
    {
        $this->fakeSite(size: 4096);
        $user = User::factory()->create();
        $link = $this->paste($user)->json('data.id');
        $grab = $this->start($user, $link);

        GrabitGrab::query()->whereKey($grab)->update(['status' => GrabitGrab::STATUS_WORKING]);

        $this->deleteJson('/api/v1/grabit/links/'.$link)
            ->assertStatus(422)
            ->assertJsonPath('error.details.link.0', 'A download from this link is still running. Cancel it first.');
        $this->assertDatabaseHas('grabit_links', ['id' => $link]);

        $this->postJson('/api/v1/grabit/grabs/'.$grab.'/cancel')->assertOk();

        $this->deleteJson('/api/v1/grabit/links/'.$link)->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSame(0, GrabitLink::query()->count());
        $this->assertSame(0, GrabitGrab::query()->count());
    }

    public function test_preferences_are_wishes_the_platform_caps_overrule(): void
    {
        config(['grabit.quota.active_jobs' => 3, 'grabit.parallel.max_slices' => 12]);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/grabit/prefs')
            ->assertOk()
            ->assertJsonPath('data.folderLabel', 'My downloads')
            ->assertJsonPath('data.maxConcurrent', 3)
            ->assertJsonPath('data.slices', 4)
            ->assertJsonPath('data.qualityPresets.0', 'best')
            ->assertJsonPath('data.limits.retentionDays', 7);

        // Six at once is what the member asked for; three is what the platform allows,
        // and the screen is told the number that will actually be used.
        $this->patchJson('/api/v1/grabit/prefs', ['folder_label' => 'School', 'max_concurrent' => 6, 'slices' => 8, 'notify_queued' => true])
            ->assertOk()
            ->assertJsonPath('data.folderLabel', 'School')
            ->assertJsonPath('data.maxConcurrent', 3)
            ->assertJsonPath('data.slices', 8)
            ->assertJsonPath('data.notifyQueued', true);

        $this->patchJson('/api/v1/grabit/prefs', ['slices' => 40])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonPath('error.details.slices.0', 'The slices field must not be greater than 12.');

        $this->patchJson('/api/v1/grabit/prefs', ['default_quality' => '9999'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.default_quality.0', 'The selected default quality is invalid.');
    }

    public function test_meta_lists_the_sources_as_the_operator_left_them_in_the_language_asked_for(): void
    {
        $this->fakeSite();
        $this->site->on = false;
        Sanctum::actingAs(User::factory()->create());

        $meta = $this->getJson('/api/v1/grabit/meta')
            ->assertOk()
            ->assertJsonPath('data.sources.0.key', 'direct')
            ->assertJsonPath('data.sources.0.enabled', false)
            ->assertJsonPath('data.sources.0.hosts', 'paste.test')
            ->assertJsonPath('data.extensions.0', 'pdf')
            ->assertJsonPath('data.limits.retention_days', 7)
            ->assertJsonPath('data.stats.folder', 'My downloads')
            ->json('data');

        $this->assertSame('Video', collect($meta['kinds'])->firstWhere('key', 'video')['label']);
        $this->assertSame(
            'ဗီဒီယို',
            collect($this->getJson('/api/v1/grabit/meta?lang=my')->json('data.kinds'))->firstWhere('key', 'video')['label'],
        );
    }

    public function test_search_says_so_when_no_catalogue_is_switched_on(): void
    {
        $this->fakeSite();
        Sanctum::actingAs(User::factory()->create());

        // The registry holds no YouTube resolver, so the screen is told the truth
        // rather than being sent a list that would arrive from a page nobody read.
        $this->getJson('/api/v1/grabit/search?q=lesson')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.available', false)
            ->assertJsonPath('meta.query', 'lesson');

        $this->getJson('/api/v1/grabit/search')->assertStatus(422)->assertJsonPath('error.code', 'validation_error');
        $this->getJson('/api/v1/grabit/search?q=lesson&limit=99')->assertStatus(422);
        $this->assertSame(0, $this->site->resolves);
    }

    public function test_a_frame_is_served_to_an_image_tag_by_token_alone(): void
    {
        $this->fakeSite();
        $this->site->thumbnailUrl = 'https://cdn.test/frame.jpg';
        $this->stream->contentType = 'image/jpeg';
        $this->stream->payload = str_repeat('J', 900);
        Sanctum::actingAs(User::factory()->create());

        $thumb = $this->postJson('/api/v1/grabit/links', ['url' => 'https://paste.test/lesson-1'])
            ->assertCreated()
            ->json('data.thumbnail');

        $this->assertMatchesRegularExpression('#^/api/v1/grabit/thumb/[0-9a-f]{32}$#', (string) $thumb);

        // No bearer token: an <img> cannot carry one, and the token is the credential.
        $this->get($thumb)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/api/v1/grabit/thumb/'.str_repeat('0', 32))->assertNotFound();
        $this->assertSame(1, GrabitLink::query()->whereNotNull('thumbnail_token')->count());
    }

    public function test_the_pump_writes_the_file_and_starts_the_retention_clock(): void
    {
        $this->fakeSite(size: 12000);
        $user = User::factory()->create();
        $grab = $this->startedOffline($user);

        $result = $this->engine()->pump($grab);

        $this->assertTrue($result['complete']);
        $this->assertSame('done', $result['status']);
        $this->assertSame(12000, $result['moved']);

        $row = $grab->refresh();
        $this->assertSame('done', (string) $row->status);
        $this->assertSame(12000, (int) $row->bytes_done);
        $this->assertSame(100.0, (float) $row->progress);
        $this->assertSame('Lesson 1.pdf', (string) $row->filename);
        $this->assertSame($this->stream->payload, Storage::disk('local')->get((string) $row->path));
        $this->assertNull($row->part_path);
        // The plan and the facts the resolve handed over share one column, so a pass
        // that wrote the file still knows which address to re-resolve from.
        $this->assertIsArray($row->meta);
        $this->assertSame('https://paste.test/720', $row->meta['reresolve'] ?? null);
        $this->assertArrayHasKey('segments', (array) $row->meta);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $row->expires_at->timestamp, 30);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $user->id, 'type' => 'grabit.done']);
    }

    public function test_a_pass_that_runs_out_of_budget_resumes_at_the_byte_it_stopped_at(): void
    {
        $this->fakeSite(size: 300000);
        $grab = $this->startedOffline(User::factory()->create());

        $first = $this->engine()->pump($grab, budgetBytes: 262144);

        $this->assertSame(262144, $first['moved']);
        $this->assertSame('queued', (string) $first['status']);

        $row = $grab->refresh();
        $this->assertSame(262144, (int) $row->bytes_done);
        $this->assertSame(262144, (int) filesize($this->workPath((string) $row->part_path)));
        $this->assertSame(262144, (int) ($row->meta['segments'][0]['done'] ?? -1));

        $second = $this->engine()->pump($row);

        $this->assertSame(37856, $second['moved']);
        $this->assertSame('done', (string) $second['status']);
        $this->assertSame(['bytes=0-299999', 'bytes=262144-299999'], $this->stream->rangesAsked);
        $this->assertSame($this->stream->payload, Storage::disk('local')->get((string) $row->refresh()->path));
    }

    public function test_a_host_that_ignores_a_range_request_is_remembered_and_the_file_starts_again(): void
    {
        $this->fakeSite(size: 5000);
        $this->stream->honoursRange = false;
        $grab = $this->startedOffline(User::factory()->create());

        $restart = $this->engine()->pump($grab);

        $this->assertSame('queued', (string) $restart['status']);
        $this->assertSame(0, $restart['moved']);
        $this->assertSame('bytes=0-4999', $this->stream->rangesAsked[0]);
        Storage::disk('local')->assertMissing((string) $grab->refresh()->part_path);

        GrabitGrab::query()->whereKey($grab->id)->update(['wait_until' => null]);

        $again = $this->engine()->pump($grab->refresh());

        // The second pass asks plainly: a host that answered one partial request with
        // the whole file is not asked again, and its bytes belong at offset zero.
        $this->assertNotFalse($again['claimed'] ?? true);
        $this->assertSame('', $this->stream->rangesAsked[1]);
        $this->assertSame('done', (string) $again['status']);
        $this->assertSame(5000, $again['bytes_done']);
        $this->assertSame($this->stream->payload, Storage::disk('local')->get((string) $grab->refresh()->path));
    }

    public function test_a_rate_limited_site_is_parked_then_failed_with_the_reason_kept(): void
    {
        $this->fakeSite(size: 9000);
        config(['grabit.limits.max_attempts' => 2, 'grabit.limits.retry_backoff_seconds' => 40]);
        $user = User::factory()->create();
        $grab = $this->startedOffline($user);
        $this->stream->status = 429;

        $parked = $this->engine()->pump($grab);

        $this->assertSame('waiting', (string) $parked['status']);
        $row = $grab->refresh();
        $this->assertSame('rate_limited', (string) $row->error_code);
        $this->assertSame('host', (string) $row->wait_code);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->wait_until);
        $this->assertSame(0, (int) $row->bytes_done);
        Storage::disk('local')->assertExists((string) $row->part_path);

        GrabitGrab::query()->whereKey($row->id)->update(['wait_until' => null]);

        $failed = $this->engine()->pump($row->refresh());

        $this->assertSame('failed', (string) $failed['status']);
        $this->assertSame(2, (int) $row->refresh()->attempts);
        $this->assertSame('red', (string) GrabitGrab::query()->find($row->id)->tone());
        Storage::disk('local')->assertMissing((string) $row->part_path);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $user->id, 'type' => 'grabit.failed']);
    }

    public function test_a_web_page_is_not_a_file_and_stops_before_a_byte_lands(): void
    {
        $this->fakeSite(size: 4096);
        $this->stream->contentType = 'text/html';
        $grab = $this->startedOffline(User::factory()->create());

        $result = $this->engine()->pump($grab);

        $this->assertSame('failed', (string) $result['status']);
        $row = $grab->refresh();
        $this->assertSame('file_type', (string) $row->error_code);
        $this->assertSame(0, (int) $row->bytes_done);
        $this->assertNull($row->path);
        $this->assertDatabaseMissing('grabit_grabs', ['id' => $row->id, 'status' => 'done']);
    }

    public function test_a_file_bigger_than_the_platform_cap_never_finishes_on_disk(): void
    {
        config(['grabit.limits.max_file_bytes' => 1048576]);
        $this->fakeSite(size: 3000000);
        $grab = $this->startedOffline(User::factory()->create());

        $this->assertSame(3000000, (int) $grab->bytes_total);

        $result = $this->engine()->pump($grab);

        $this->assertSame('failed', (string) $result['status']);
        $row = $grab->refresh();
        $this->assertSame('too_large', (string) $row->error_code);
        $this->assertSame(0, (int) $row->bytes_done);
        $this->assertNull($row->path);
        Storage::disk('local')->assertMissing((string) $row->part_path);
    }

    public function test_a_pass_gives_one_member_one_row_and_two_members_two(): void
    {
        $this->fakeSite(size: 4096);
        $one = User::factory()->create();
        $two = User::factory()->create();
        $this->startedOffline($one, '720');
        $this->startedOffline($one, '1080');
        $this->startedOffline($two, '720');

        $first = $this->engine()->pumpDue(3);

        // Three rows were waiting, but a pass gives one member no more than one of them:
        // a single busy download cannot hold the pump to itself.
        $this->assertSame(2, $first['worked']);
        $this->assertSame(2, $first['done']);
        $this->assertSame(1, GrabitGrab::query()->where('status', 'queued')->count());

        $second = $this->engine()->pumpDue(3);

        $this->assertSame(1, $second['worked']);
        $this->assertSame(3, GrabitGrab::query()->where('status', 'done')->count());
    }

    public function test_a_row_a_live_worker_holds_is_left_alone(): void
    {
        $this->fakeSite(size: 4096);
        $grab = $this->startedOffline(User::factory()->create());
        GrabitGrab::query()->whereKey($grab->id)->update(['status' => GrabitGrab::STATUS_WORKING, 'heartbeat_at' => now()]);

        $result = $this->engine()->pump($grab->refresh());

        $this->assertFalse($result['claimed']);
        $this->assertSame(0, $result['moved']);
        $this->assertSame(0, $this->stream->fetches);
        $this->assertSame('working', (string) $grab->refresh()->status);
    }

    public function test_the_sweep_clears_expired_copies_a_quiet_worker_and_an_unfinished_paste(): void
    {
        $this->fakeSite(size: 6000);
        $user = User::factory()->create();
        $finished = $this->engine()->pump($this->startedOffline($user));
        $done = GrabitGrab::query()->findOrFail((int) $finished['id']);
        $done->forceFill(['expires_at' => now()->subDay()])->save();

        GrabitGrab::query()->insert([
            'user_id' => (int) $user->id,
            'source_url' => 'https://cdn.test/abandoned.mp4',
            'filename' => 'abandoned.mp4',
            'status' => GrabitGrab::STATUS_WORKING,
            'bytes_done' => 4096,
            'heartbeat_at' => now()->subHours(3),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $stray = 'grabit/'.$user->id.'/999998.part';
        Storage::disk('local')->put($stray, 'left behind');
        touch($this->workPath($stray), time() - 7200);

        $link = GrabitLink::query()->create([
            'user_id' => (int) $user->id,
            'url' => 'https://paste.test/abandoned',
            'url_hash' => GrabitLink::hashOf('https://paste.test/abandoned'),
            'host' => 'paste.test',
            'status' => GrabitLink::STATUS_RESOLVING,
        ]);
        GrabitLink::query()->whereKey($link->id)->update(['updated_at' => now()->subHours(2)]);

        $tally = $this->engine()->sweep();

        $this->assertSame(1, $tally['purged']);
        $this->assertSame(6000, $tally['reclaimed_bytes']);
        $this->assertSame(1, $tally['reset']);
        $this->assertSame(1, $tally['links']);
        $this->assertSame(1, $tally['parts']);

        Storage::disk('local')->assertMissing((string) $done->path);
        $this->assertSame('purged', (string) $done->refresh()->status);
        $this->assertSame('queued', (string) GrabitGrab::query()->where('filename', 'abandoned.mp4')->value('status'));
        $this->assertSame('error', (string) $link->refresh()->status);
        $this->assertSame('stale', (string) $link->refresh()->error_code);
        Storage::disk('local')->assertMissing($stray);
    }

    // ── the doubles and the fixtures ────────────────────────────────────────

    /**
     * The site and the file server, both answering out of memory.
     */
    private function fakeSite(int $size = 4096, string $payload = ''): void
    {
        $payload = $payload !== '' ? $payload : str_repeat('A', $size);

        $this->stream = new FakeGrabByteStream(payload: $payload);
        $this->site = new FakeGrabSource(size: strlen($payload));

        $this->app->instance(ByteStream::class, $this->stream);
        $this->app->instance(SourceRegistry::class, new SourceRegistry([$this->site]));
    }

    private function paste(User $user, string $url = 'https://paste.test/lesson-1'): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/v1/grabit/links', ['url' => $url]);
    }

    /**
     * A queue row the member asked for through the API, as its id.
     *
     * @param  array<string, mixed>  $choice
     */
    private function start(User $user, int|string $link, array $choice = []): int
    {
        return (int) $this->postJson('/api/v1/grabit/grabs', ['link_id' => $link] + $choice)
            ->assertCreated()
            ->json('data.0.id');
    }

    /**
     * The same row without the HTTP layer in the way, for the pump's own tests.
     */
    private function startedOffline(User $user, string $quality = '720'): GrabitGrab
    {
        $link = GrabitLink::query()->create([
            'user_id' => (int) $user->id,
            'url' => 'https://paste.test/'.$quality,
            'url_hash' => GrabitLink::hashOf('https://paste.test/'.$quality),
            'host' => 'paste.test',
            'resolver' => 'direct',
            'kind' => 'file',
            'status' => GrabitLink::STATUS_READY,
        ]);

        return $this->app->make(GrabQueue::class)->start($user, $link, ['quality' => $quality])[0];
    }

    private function engine(): GrabEngine
    {
        return $this->app->make(GrabEngine::class);
    }

    private function workPath(string $relative): string
    {
        return Storage::disk((string) config('grabit.disk', 'local'))->path($relative);
    }
}
