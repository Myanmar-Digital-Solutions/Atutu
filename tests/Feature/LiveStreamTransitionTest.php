<?php

namespace Tests\Feature;

use App\Modules\Bookings\Events\LiveStreamStateChanged;
use App\Modules\Bookings\Models\BookingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class LiveStreamTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_crossing_publishes_live_state_once_per_crossing(): void
    {
        Event::fake([LiveStreamStateChanged::class]);

        $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=crossing',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHours(2),
        ]);

        $this->artisan('bookings:live-transitions')->assertSuccessful();
        $this->artisan('bookings:live-transitions')->assertSuccessful();

        Event::assertDispatchedTimes(LiveStreamStateChanged::class, 1);
        Event::assertDispatched(
            LiveStreamStateChanged::class,
            fn (LiveStreamStateChanged $transition) => $transition->state === BookingEvent::LIVE_STATE_LIVE,
        );
    }

    public function test_end_crossing_publishes_replay_state(): void
    {
        Event::fake([LiveStreamStateChanged::class]);

        $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=encore',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'live_replay_url' => 'https://www.youtube.com/watch?v=encore-replay',
            'starts_at' => now()->subHours(3),
            'ends_at' => now()->subMinute(),
        ]);

        $this->artisan('bookings:live-transitions')->assertSuccessful();

        Event::assertDispatchedTimes(LiveStreamStateChanged::class, 1);
        Event::assertDispatched(
            LiveStreamStateChanged::class,
            fn (LiveStreamStateChanged $transition) => $transition->state === BookingEvent::LIVE_STATE_REPLAY,
        );
    }

    public function test_scheduled_event_stays_silent(): void
    {
        Event::fake([LiveStreamStateChanged::class]);

        $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=upnext',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(3),
        ]);

        $this->artisan('bookings:live-transitions')->assertSuccessful();

        Event::assertNotDispatched(LiveStreamStateChanged::class);
    }

    public function test_crossing_older_than_the_window_stays_silent(): void
    {
        Event::fake([LiveStreamStateChanged::class]);

        $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=missed',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'starts_at' => now()->subMinutes(10),
            'ends_at' => now()->addHours(2),
        ]);

        $this->artisan('bookings:live-transitions')->assertSuccessful();

        Event::assertNotDispatched(LiveStreamStateChanged::class);
    }

    public function test_event_without_stream_stays_silent(): void
    {
        Event::fake([LiveStreamStateChanged::class]);

        $this->event([
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHours(2),
        ]);

        $this->artisan('bookings:live-transitions')->assertSuccessful();

        Event::assertNotDispatched(LiveStreamStateChanged::class);
    }

    public function test_unusable_stream_kind_stays_silent(): void
    {
        Event::fake([LiveStreamStateChanged::class]);

        $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=broken',
            'live_stream_kind' => 'carrier-pigeon',
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHours(2),
        ]);

        $this->artisan('bookings:live-transitions')->assertSuccessful();

        Event::assertNotDispatched(LiveStreamStateChanged::class);
    }

    private function event(array $attributes = []): BookingEvent
    {
        return BookingEvent::query()->create(array_merge([
            'slug' => 'show-'.Str::lower(Str::random(8)),
            'title' => 'MDMA 2026 Awards Night',
            'category' => BookingEvent::CATEGORY_MUSIC,
            'venue_name' => 'Wedhani Theatre',
            'address' => 'Yangon',
            'city' => 'Yangon',
            'timezone' => 'Asia/Yangon',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(2),
            'organizer_name' => 'YTV',
            'status' => BookingEvent::STATUS_PUBLISHED,
            'currency' => 'ATT',
        ], $attributes));
    }
}
