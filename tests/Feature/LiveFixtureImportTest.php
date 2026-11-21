<?php

namespace Tests\Feature;

use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Services\FixtureImporter;
use App\Modules\Live\Support\FixtureFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An operator should not have to type tonight's card into the admin panel to watch it.
 *
 * But the feed is somebody else's data, and the hub is Atutu's promise: so the import
 * follows a schedule it did not write, and refuses to overwrite the decisions
 * (scores, publication, deletions) that a human made on top of it.
 */
class LiveFixtureImportTest extends TestCase
{
    use RefreshDatabase;

    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_the_sample_feed_lands_on_the_schedule_ready_to_watch(): void
    {
        $report = $this->import();

        $this->assertSame(8, $report['created']);
        $this->assertSame(0, $report['skipped']);
        $this->assertCount(8, LiveMatch::query()->pluck('slug')->unique());

        $match = LiveMatch::query()->first();

        $this->assertTrue($match->hasFeed());
        $this->assertSame(LiveMatch::STATUS_PUBLISHED, $match->status);

        // The hub's own rails are what a member sees, so an import that cannot fill
        // them has not actually put a match on air.
        $this->assertNotEmpty(LiveMatch::query()->upcoming()->get());
        $this->assertSame('football', LiveMatch::query()->where('city', 'London')->value('sport'));
    }

    public function test_reading_the_same_feed_twice_changes_nothing(): void
    {
        $this->import();

        $report = $this->import();

        $this->assertSame(0, $report['created']);
        $this->assertSame(0, $report['updated']);
        $this->assertSame(8, $report['skipped']);
        $this->assertSame(8, LiveMatch::query()->count());
    }

    public function test_a_moved_kickoff_is_followed_and_a_typed_score_is_not_overwritten(): void
    {
        // A feed that names its own fixture is the stable case: the identity does not
        // move when the whistle does, so a reschedule updates instead of duplicating.
        $row = fn (string $when): array => [
            'slug' => 'yangun-shan-night',
            'title' => 'Yangon United v Shan United',
            'sport' => 'football',
            'timezone' => 'Asia/Yangon',
            'starts_at' => $when,
            'feed_url' => 'https://example.com/live/yangon-shan',
        ];

        $feed = $this->writeFeed([$row(now('Asia/Yangon')->addDays(2)->setTime(16, 0)->format('Y-m-d H:i'))]);

        $this->import($feed);

        $match = LiveMatch::query()->first();
        $match->forceFill(['score_a' => 2, 'score_b' => 1, 'status' => LiveMatch::STATUS_ARCHIVED])->save();

        $moved = now('Asia/Yangon')->addDays(2)->setTime(19, 30)->format('Y-m-d H:i');

        $report = $this->import($feed, [$row($moved)]);

        $this->assertSame(1, $report['updated']);
        $this->assertSame(1, LiveMatch::query()->count());

        $fresh = $match->fresh();

        $this->assertSame($moved, $fresh->starts_at->timezone('Asia/Yangon')->format('Y-m-d H:i'));
        $this->assertSame(2, (int) $fresh->score_a);
        $this->assertSame(LiveMatch::STATUS_ARCHIVED, $fresh->status);
    }

    public function test_a_fixture_an_operator_deleted_stays_deleted(): void
    {
        $this->import();

        $victim = LiveMatch::query()->first();
        $victim->delete();

        $report = $this->import();

        $this->assertSame(0, $report['created']);
        $this->assertSame(0, $report['updated']);
        $this->assertStringContainsString('stays deleted', implode("\n", $report['notes']));
        $this->assertTrue($victim->fresh()->trashed());
    }

    public function test_rows_that_are_not_fixtures_are_reported_instead_of_written(): void
    {
        $feed = $this->writeFeed([
            ['title' => 'Real card', 'sport' => 'boxing', 'starts_at' => '+4 days 19:00', 'feed_url' => 'https://example.com/live/real'],
            ['sport' => 'boxing', 'starts_at' => '+4 days 19:00'],
            ['title' => 'No whistle', 'sport' => 'boxing'],
            ['title' => 'Bad clock', 'sport' => 'boxing', 'starts_at' => 'the day after tomorrowish'],
            ['title' => 'Ancient history', 'sport' => 'boxing', 'starts_at' => now()->subDays(90)->format('Y-m-d H:i')],
            ['title' => 'Not a link', 'sport' => 'boxing', 'starts_at' => '+4 days 19:00', 'feed_url' => 'javascript:alert(1)'],
        ]);

        $report = $this->import($feed);

        $this->assertSame(1, $report['created']);
        $this->assertSame(5, $report['skipped']);
        $this->assertCount(5, $report['notes']);
        $this->assertStringContainsString('has no title', $report['notes'][0]);
        $this->assertStringContainsString('not http(s)', $report['notes'][4]);
        $this->assertSame(1, LiveMatch::query()->count());
    }

    /**
     * The whole point of keeping a `timezone` column: a 19:30 kickoff in London is not
     * a 19:30 kickoff in Yangon, and a hub that stores the wall clock shows the wrong
     * night to everyone.
     */
    public function test_a_kickoff_is_stored_as_the_moment_it_means_not_the_clock_it_shows(): void
    {
        $day = now()->addDays(3)->format('Y-m-d');

        $report = $this->import($this->writeFeed([
            ['title' => 'London night', 'sport' => 'tennis', 'timezone' => 'Europe/London', 'starts_at' => $day.' 20:00'],
            ['title' => 'Yangon night', 'sport' => 'tennis', 'timezone' => 'Asia/Yangon', 'starts_at' => $day.' 20:00'],
        ]));

        $this->assertSame(2, $report['created']);

        $london = LiveMatch::query()->where('title', 'London night')->first();
        $yangon = LiveMatch::query()->where('title', 'Yangon night')->first();

        $this->assertSame(
            Carbon::parse($day.' 20:00', 'Europe/London')->utc()->timestamp,
            $london->starts_at->timestamp,
        );
        $this->assertSame(
            Carbon::parse($day.' 20:00', 'Asia/Yangon')->utc()->timestamp,
            $yangon->starts_at->timestamp,
        );
        $this->assertNotSame($london->starts_at->timestamp, $yangon->starts_at->timestamp);
    }

    public function test_an_unknown_sport_is_still_a_broadcast_just_not_a_rail(): void
    {
        $report = $this->import($this->writeFeed([
            ['title' => 'Sepak takraw final', 'sport' => 'Sepak Takraw', 'starts_at' => '+5 days 10:00'],
        ]));

        $this->assertSame(1, $report['created']);
        $this->assertSame(LiveMatch::SPORT_OTHER, LiveMatch::query()->value('sport'));
        $this->assertSame(LiveMatch::STATUS_DRAFT, LiveMatch::query()->value('status'));
    }

    public function test_a_feed_kind_is_read_off_the_address_it_was_given(): void
    {
        $this->import($this->writeFeed([
            ['title' => 'Stream one', 'sport' => 'football', 'starts_at' => '+2 days 12:00', 'feed_url' => 'https://youtu.be/abcdef'],
            ['title' => 'Playlist two', 'sport' => 'football', 'starts_at' => '+2 days 15:00', 'feed_url' => 'https://cdn.example.org/a/b.m3u8'],
            ['title' => 'Page three', 'sport' => 'football', 'starts_at' => '+2 days 18:00', 'feed_url' => 'https://feeds.example.org/watch'],
        ]));

        $this->assertSame(LiveMatch::FEED_YOUTUBE, LiveMatch::query()->where('title', 'Stream one')->value('feed_kind'));
        $this->assertSame(LiveMatch::FEED_HLS, LiveMatch::query()->where('title', 'Playlist two')->value('feed_kind'));
        $this->assertSame(LiveMatch::FEED_EMBED, LiveMatch::query()->where('title', 'Page three')->value('feed_kind'));
    }

    public function test_a_remote_feed_is_only_read_from_a_host_the_operator_named(): void
    {
        config(['atutu.live_hub.import' => array_merge(
            (array) config('atutu.live_hub.import'),
            ['source' => 'url', 'url' => 'https://feeds.example.org/card.json', 'hosts' => []],
        )]);

        // Stubbed before the refusals are checked, so a request that should never have
        // been made is caught here rather than reaching the network from a test.
        Http::fake([
            'feeds.example.org/*' => Http::response([
                ['title' => 'Imported from the partner', 'sport' => 'cricket', 'starts_at' => '+6 days 14:00'],
            ]),
        ]);

        $this->assertSame(
            'The fixture host [feeds.example.org] is not in atutu.live_hub.import.hosts.',
            $this->failureMessage(),
        );

        Http::assertNothingSent();

        config(['atutu.live_hub.import.hosts' => ['feeds.example.org']]);

        $this->assertSame(
            'A fixture feed must be fetched over https.',
            $this->failureMessage('http://feeds.example.org/card.json'),
        );

        Http::assertNothingSent();

        $report = app(FixtureImporter::class)->import();

        $this->assertSame(1, $report['created']);
        $this->assertSame('Imported from the partner', LiveMatch::query()->value('title'));
        $this->assertSame(1, LiveMatch::query()->count());
    }

    public function test_a_dry_run_reports_what_it_would_do_and_writes_nothing(): void
    {
        $report = app(FixtureImporter::class)->import(dryRun: true);

        $this->assertSame(8, $report['created']);
        $this->assertSame(0, LiveMatch::query()->count());
    }

    public function test_the_command_imports_and_prints_the_tally(): void
    {
        $this->artisan('live:import-fixtures')
            ->expectsOutputToContain('Read 8 fixture(s) from file:resources/live/fixtures.json.')
            ->expectsOutputToContain('imported 8 new')
            ->assertSuccessful();

        $this->assertSame(8, LiveMatch::query()->count());

        $this->artisan('live:import-fixtures --dry-run --limit=3')
            ->expectsOutputToContain('Read 3 fixture(s)')
            ->assertSuccessful();
    }

    public function test_a_missing_file_is_an_error_the_operator_can_act_on(): void
    {
        $this->artisan('live:import-fixtures --path=resources/live/nope.json')
            ->expectsOutputToContain('is not there')
            ->assertFailed();
    }

    private function import(?string $feed = null, array $rows = []): array
    {
        if ($feed !== null && $rows !== []) {
            file_put_contents($feed, (string) json_encode(['fixtures' => $rows]));
        }

        return app(FixtureImporter::class)->import(
            target: $feed ?? 'resources/live/fixtures.json',
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function writeFeed(array $rows): string
    {
        $path = storage_path('framework/testing/fixtures-'.Str::lower(Str::random(8)).'.json');

        $this->written[] = $path;

        file_put_contents($path, (string) json_encode(['fixtures' => $rows]));

        return $path;
    }

    private function failureMessage(?string $url = null): string
    {
        try {
            app(FixtureFeed::class)->read('url', $url);
        } catch (\Throwable $error) {
            return $error->getMessage();
        }

        return '';
    }
}
