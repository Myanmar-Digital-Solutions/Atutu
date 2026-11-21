<?php

namespace Tests\Feature;

use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaShowtimeSeat;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Layouts\LayoutTarget;
use App\Modules\Integrations\Ai\Layouts\LayoutTargets;
use App\Modules\Integrations\Ai\Services\AiLayoutService;
use App\Modules\Integrations\Models\AiLayoutRequest;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Settings\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AiLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ai.driver' => 'gemini',
            'services.ai.gemini.api_key' => 'test-key',
            'services.ai.gemini.model' => 'gemini-3.5-flash-lite',
            'atutu.ai_layout.enabled' => true,
            'atutu.ai_layout.apply' => false,
        ]);
    }

    public function test_json_mode_is_requested_and_the_payload_is_parsed(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => '{"rows":8,"seats_per_row":10}']]]],
                ],
            ]),
        ]);

        $payload = app(AiClient::class)->generateJson('Plan seats');

        $this->assertSame(['rows' => 8, 'seats_per_row' => 10], $payload);

        Http::assertSent(
            fn (Request $request): bool => $request['generationConfig']['responseMimeType']
                === 'application/json'
        );
    }

    public function test_generated_layout_keeps_only_sections_the_business_has(): void
    {
        $business = $this->business([
            'description' => 'Rooftop tea house with a view of the river.',
            'photos' => ['tea-1.jpg'],
            'opening_hours' => ['mon' => ['open' => '10:00', 'close' => '22:00']],
            'address' => '33 Maha Bandulan Road',
        ]);

        $this->fakeJson([
            'sections' => ['gallery', 'menu', 'overview', 'gallery'],
            'hero' => 'menu',
            'highlight_count' => 4,
            'reason' => 'Photos sell this one.',
        ]);

        $result = $this->layouts()->process($this->queue('business_page', $business->id), false);

        $this->assertSame('generated', $result['status']);

        $layout = AiLayoutRequest::query()
            ->where('target', 'business_page')
            ->where('subject_id', $business->id)
            ->firstOrFail()
            ->layout;

        $this->assertSame(['gallery', 'overview', 'location', 'hours'], $layout['sections']);
        $this->assertNotContains('menu', $layout['available_sections']);
        $this->assertSame('gallery', $layout['hero']);
        $this->assertSame(0, $layout['highlight_count']);
        $this->assertSame('gemini', $this->row('business_page', $business->id)->driver);
        $this->assertSame('gemini-3.5-flash-lite', $this->row('business_page', $business->id)->model);
    }

    public function test_output_that_breaks_the_rules_falls_back_to_the_template(): void
    {
        $business = $this->business([
            'description' => 'Family bakery.',
            'address' => '8 Daw Khin Kyi Drive',
        ]);

        $this->fakeJson(['sections' => ['menu', 'hero'], 'hero' => 'video']);

        $result = $this->layouts()->process($this->queue('business_page', $business->id), false);

        $this->assertSame('fallback', $result['status']);
        $this->assertSame('Model output did not match the layout rules.', $result['error']);

        $layout = $this->row('business_page', $business->id)->layout;

        $this->assertSame(['overview', 'location'], $layout['sections']);
        $this->assertSame('plain', $layout['hero']);
    }

    public function test_a_provider_failure_still_leaves_a_usable_layout(): void
    {
        $business = $this->business(['description' => 'Nail studio.', 'address' => '12 Thein Phyoe St']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $result = $this->layouts()->process($this->queue('business_page', $business->id), false);

        $this->assertSame('fallback', $result['status']);
        $this->assertStringContainsString('User location is not supported', $result['error']);
        $this->assertSame(['overview', 'location'], $this->row('business_page', $business->id)->layout['sections']);
        $this->assertSame(1, (int) $this->row('business_page', $business->id)->attempts);
    }

    public function test_a_seating_layout_is_only_written_onto_an_empty_showtime(): void
    {
        [$venue, $movie] = $this->cinema();

        $showtime = $this->showtime($venue, $movie, ['total_seats' => 48]);
        $taken = $this->showtime($venue, $movie, ['total_seats' => 40, 'screen_name' => 'Screen 2']);
        $taken->forceFill(['seat_layout' => ['rows' => 4, 'seats_per_row' => 10]])->save();

        $this->fakeJson(['rows' => 6, 'seats_per_row' => 8, 'aisle_after' => 3, 'reason' => 'Short room.']);

        $result = $this->layouts()->process($this->queue('cinema_seats', $showtime->id), true);

        $this->assertSame('generated', $result['status']);
        $this->assertTrue($result['applied']);

        $showtime->refresh();
        $this->assertSame(6, $showtime->seat_layout['rows']);
        $this->assertSame(48, (int) $showtime->total_seats);
        $this->assertSame(48, CinemaShowtimeSeat::query()->where('cinema_showtime_id', $showtime->id)->count());
        $this->assertNotNull($this->row('cinema_seats', $showtime->id)->applied_at);

        $this->fakeJson(['rows' => 5, 'seats_per_row' => 8, 'aisle_after' => 2]);

        $second = $this->layouts()->process($this->queue('cinema_seats', $taken->id, force: true), true);

        $this->assertFalse($second['applied']);
        $this->assertSame(40, (int) $taken->refresh()->total_seats);
    }

    public function test_seating_output_that_does_not_match_the_capacity_falls_back_to_a_balanced_grid(): void
    {
        [$venue, $movie] = $this->cinema();
        $showtime = $this->showtime($venue, $movie, ['total_seats' => 48]);

        $this->fakeJson(['rows' => 7, 'seats_per_row' => 8, 'aisle_after' => 3]);

        $result = $this->layouts()->process($this->queue('cinema_seats', $showtime->id), true);

        $this->assertSame('fallback', $result['status']);
        $this->assertTrue($result['applied']);

        $layout = $this->row('cinema_seats', $showtime->id)->layout;

        $this->assertSame(6, $layout['rows']);
        $this->assertSame(8, $layout['seats_per_row']);
        $this->assertSame(48, $layout['total_seats']);
        $this->assertSame(48, CinemaShowtimeSeat::query()->where('cinema_showtime_id', $showtime->id)->count());
    }

    public function test_applying_a_theme_writes_the_admin_settings(): void
    {
        $this->fakeJson([
            'primary_color' => '#0F7B6D',
            'accent_color' => '#FF7043',
            'surface_color' => '#FAFAFA',
            'dark_mode' => 'light',
            'font_family' => 'Poppins',
            'border_radius' => 18,
            'sidebar_style' => 'brand',
            'reason' => 'Teal reads calmly under daylight.',
        ]);

        $result = $this->layouts()->process($this->queue('app_theme'), true);

        $this->assertSame('generated', $result['status']);
        $this->assertTrue($result['applied']);

        $settings = app(SettingsRepository::class);

        $this->assertSame('#0f7b6d', $settings->get('theme.primary_color'));
        $this->assertSame('Poppins', $settings->get('theme.font_family'));
        $this->assertSame(18, $settings->get('theme.border_radius'));
    }

    public function test_applying_a_page_layout_stores_the_block_order_on_the_business(): void
    {
        $business = $this->business([
            'description' => 'Seafood grill by the jetty.',
            'photos' => ['grill-1.jpg'],
            'address' => '7 Jetty Road',
        ]);

        $this->fakeJson([
            'sections' => ['gallery', 'overview', 'location'],
            'hero' => 'gallery',
            'highlight_count' => 2,
            'reason' => 'Photos decide this one.',
        ]);

        $result = $this->layouts()->process($this->queue('business_page', $business->id), true);

        $this->assertSame('generated', $result['status']);
        $this->assertTrue($result['applied']);

        $stored = $business->refresh()->page_layout;

        $this->assertSame(['gallery', 'overview', 'location'], $stored['sections']);
        $this->assertSame('gallery', $stored['hero']);
        $this->assertSame(0, $stored['highlight_count']);
        $this->assertArrayNotHasKey('available_sections', $stored);

        $again = $this->layouts()->process($this->queue('business_page', $business->id, force: true), true);

        $this->assertFalse($again['applied']);
        $this->assertSame(['gallery', 'overview', 'location'], $business->refresh()->page_layout['sections']);
    }

    public function test_the_scheduled_run_refuses_to_spend_calls_while_disabled(): void
    {
        config(['atutu.ai_layout.enabled' => false]);

        $business = $this->business(['description' => 'Book shop.', 'address' => '1 Street']);
        $this->layouts()->enqueue('business_page', $business->id);
        $this->fakeJson(['sections' => ['overview'], 'hero' => 'plain']);

        Http::fake();

        $this->artisan('ai:layouts:generate')
            ->expectsOutputToContain('switched off')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    public function test_the_command_processes_only_within_the_run_budget(): void
    {
        config(['atutu.ai_layout.max_per_run' => 2]);

        $first = $this->business(['description' => 'Tea shop one.', 'address' => '1 Street']);
        $second = $this->business(['description' => 'Tea shop two.', 'address' => '2 Street']);
        $third = $this->business(['description' => 'Tea shop three.', 'address' => '3 Street']);

        $layouts = $this->layouts();
        $layouts->enqueue('business_page', $first->id);
        $layouts->enqueue('business_page', $second->id);
        $layouts->enqueue('business_page', $third->id);

        $this->fakeJson(['sections' => ['overview'], 'hero' => 'plain']);

        $this->artisan('ai:layouts:generate')
            ->expectsOutputToContain('2 generated')
            ->assertExitCode(0);

        $this->assertSame(2, AiLayoutRequest::query()->where('status', AiLayoutRequest::STATUS_GENERATED)->count());
        $this->assertSame(1, AiLayoutRequest::query()->where('status', AiLayoutRequest::STATUS_PENDING)->count());
    }

    public function test_auto_queue_skips_subjects_that_already_have_a_row(): void
    {
        $business = $this->business(['description' => 'Barber.', 'address' => '9 Street']);
        $layouts = $this->layouts();

        $this->assertSame([$business->id], $this->target('business_page')->candidates(5));

        $queued = $layouts->queueCandidates(5);

        $this->assertSame(['business_page' => 1], $queued);
        $this->assertSame([], $layouts->queueCandidates(5));
    }

    private function layouts(): AiLayoutService
    {
        return app(AiLayoutService::class);
    }

    private function target(string $key): LayoutTarget
    {
        return app(LayoutTargets::class)->get($key);
    }

    private function queue(string $target, int $subjectId = 0, bool $force = false): AiLayoutRequest
    {
        return $this->layouts()->enqueue($target, $subjectId, AiLayoutRequest::SOURCE_MANUAL, $force);
    }

    private function row(string $target, int $subjectId): AiLayoutRequest
    {
        return AiLayoutRequest::query()
            ->where('target', $target)
            ->where('subject_id', $subjectId)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fakeJson(array $payload): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => json_encode($payload)]]]]],
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function business(array $attributes): Business
    {
        return Business::query()->create(array_merge([
            'name' => 'Atutu Test Business',
            'slug' => 'atutu-'.Str::lower(Str::random(8)),
            'category' => 'entertainment',
            'is_featured' => true,
            'is_active' => true,
            'latitude' => 16.87,
            'longitude' => 96.19,
        ], $attributes));
    }

    /**
     * @return array{CinemaVenue, CinemaMovie}
     */
    private function cinema(): array
    {
        $venue = CinemaVenue::query()->create([
            'slug' => 'cinema-'.Str::lower(Str::random(8)),
            'name' => 'Thakaldaw Cinema',
            'description' => 'Three screens downtown.',
            'address' => 'Kabaung Thein Road',
            'city' => 'Yangon',
            'phone' => '01-987654',
            'amenities' => ['Parking'],
            'screen_count' => 3,
            'currency' => 'ATT',
            'status' => CinemaVenue::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $movie = CinemaMovie::query()->create([
            'slug' => 'movie-'.Str::lower(Str::random(8)),
            'title' => 'The Last Ferry',
            'synopsis' => 'A river crossing changes everything.',
            'genres' => ['Drama'],
            'duration_minutes' => 118,
            'age_rating' => '13+',
            'language' => 'Burmese',
            'status' => CinemaMovie::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        return [$venue, $movie];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function showtime(CinemaVenue $venue, CinemaMovie $movie, array $attributes = []): CinemaShowtime
    {
        $startsAt = now()->addDays(5);

        return CinemaShowtime::query()->create(array_merge([
            'cinema_venue_id' => $venue->id,
            'cinema_movie_id' => $movie->id,
            'screen_name' => 'Screen 1',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMinutes(118),
            'base_price' => 30000,
            'currency' => 'ATT',
            'total_seats' => 48,
            'seats_sold' => 0,
            'status' => CinemaShowtime::STATUS_SCHEDULED,
            'sales_start_at' => now()->subDay(),
            'sales_end_at' => $startsAt->copy()->subMinutes(30),
        ], $attributes));
    }
}
