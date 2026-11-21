<?php

namespace Tests\Feature;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Atutu does not host the video: it owns the door in front of somebody else's stream.
 * These tests are about that door — who gets a playback address and who does not.
 */
class EventLiveStreamTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_free_simulcast_plays_for_anyone(): void
    {
        $event = $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=mdma2026',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'broadcaster_name' => 'YTV',
            'live_starts_at' => now()->subHour(),
            'live_ends_at' => now()->addHours(2),
        ]);

        $page = $this->getJson('/api/events/'.$event->slug.'/live')
            ->assertOk()
            ->assertJsonPath('data.state', BookingEvent::LIVE_STATE_LIVE)
            ->assertJsonPath('data.allowed', true)
            ->assertJsonPath('data.playback_url', 'https://www.youtube.com/watch?v=mdma2026')
            ->assertJsonPath('data.realtime_channel', 'event.'.$event->id.'.live')
            ->assertJsonPath('data.chat_enabled', true);

        // The embedded event card is served to everyone, so it must never carry the
        // address — that lives only on the per-viewer answer above.
        $page->assertJsonMissingPath('data.event.live.playback_url');
    }

    public function test_a_ticket_only_broadcast_waits_for_a_seat(): void
    {
        $event = $this->event([
            'live_stream_url' => 'https://stream.example.test/private.m3u8',
            'live_stream_kind' => BookingEvent::STREAM_HLS,
            'live_access' => BookingEvent::LIVE_ACCESS_TICKET,
            'live_starts_at' => now()->subHour(),
            'live_ends_at' => now()->addHours(2),
        ]);

        $this->getJson('/api/events/'.$event->slug.'/live')
            ->assertOk()
            ->assertJsonPath('data.allowed', false)
            ->assertJsonPath('data.denied_reason', 'login_required')
            ->assertJsonPath('data.playback_url', null);

        $stranger = $this->user();
        Sanctum::actingAs($stranger);

        $this->getJson('/api/events/'.$event->slug.'/live')
            ->assertOk()
            ->assertJsonPath('data.denied_reason', 'ticket_required')
            ->assertJsonPath('data.playback_url', null);

        $attendee = $this->user();
        $this->issueTicket($event, $attendee);

        Sanctum::actingAs($attendee);

        $this->getJson('/api/events/'.$event->slug.'/live')
            ->assertOk()
            ->assertJsonPath('data.allowed', true)
            ->assertJsonPath('data.playback_url', 'https://stream.example.test/private.m3u8');
    }

    public function test_a_members_broadcast_opens_through_the_membership_door(): void
    {
        $event = $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=members-only',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'live_access' => BookingEvent::LIVE_ACCESS_MEMBERS,
            'live_starts_at' => now()->subHour(),
            'live_ends_at' => now()->addHours(2),
        ]);

        $plan = MembershipPlan::query()->create([
            'name' => 'Atutu Pro',
            'slug' => 'atutu-pro-'.Str::lower(Str::random(6)),
            'price' => 12000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'is_active' => true,
        ]);

        $member = $this->user();

        Sanctum::actingAs($member);
        $this->getJson('/api/events/'.$event->slug.'/live')
            ->assertOk()
            ->assertJsonPath('data.denied_reason', 'membership_required');

        MembershipSubscription::query()->create([
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => MembershipSubscription::STATUS_ACTIVE,
            'price_paid' => $plan->price,
            'currency' => $plan->currency,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
        ]);

        $this->getJson('/api/events/'.$event->slug.'/live')
            ->assertOk()
            ->assertJsonPath('data.allowed', true)
            ->assertJsonPath('data.playback_url', 'https://www.youtube.com/watch?v=members-only');
    }

    public function test_the_schedule_reports_where_the_show_is(): void
    {
        $soon = $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=upcoming',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'live_starts_at' => now()->addMinutes(90),
            'live_ends_at' => now()->addHours(3),
        ]);

        $this->getJson('/api/events/'.$soon->slug.'/live')
            ->assertOk()
            ->assertJsonPath('data.state', BookingEvent::LIVE_STATE_SCHEDULED)
            ->assertJsonPath('data.live', false);

        $past = $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=finished',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'live_replay_url' => 'https://www.youtube.com/watch?v=encore',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDays(2)->addHours(3),
            'live_starts_at' => now()->subDays(2),
            'live_ends_at' => now()->subDays(2)->addHours(3),
        ]);

        $this->getJson('/api/events/'.$past->slug.'/live')
            ->assertOk()
            ->assertJsonPath('data.state', BookingEvent::LIVE_STATE_REPLAY)
            ->assertJsonPath('data.playback_url', 'https://www.youtube.com/watch?v=encore');
    }

    public function test_only_the_organizer_can_push_a_cue(): void
    {
        $organizer = $this->user();
        $event = $this->event([
            'organizer_user_id' => $organizer->id,
            'live_stream_url' => 'https://www.youtube.com/watch?v=stage',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
            'live_starts_at' => now()->subHour(),
            'live_ends_at' => now()->addHours(2),
        ]);

        $body = ['kind' => 'nominee', 'message' => 'And the award goes to…'];

        Sanctum::actingAs($organizer);
        $this->postJson('/api/events/'.$event->slug.'/live/cue', $body)
            ->assertAccepted()
            ->assertJsonPath('data.kind', 'nominee');

        $this->postJson('/api/events/'.$event->slug.'/live/cue', ['kind' => 'rumour', 'message' => 'x'])
            ->assertStatus(422);

        Sanctum::actingAs($this->user());
        $this->postJson('/api/events/'.$event->slug.'/live/cue', $body)->assertForbidden();
    }

    public function test_the_live_layer_disappears_when_the_flag_is_off(): void
    {
        $event = $this->event([
            'live_stream_url' => 'https://www.youtube.com/watch?v=switched-off',
            'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
        ]);

        config(['atutu.live.enabled' => false]);

        $this->getJson('/api/events/'.$event->slug.'/live')->assertNotFound();
    }

    private function issueTicket(BookingEvent $event, User $user): BookingTicket
    {
        $type = BookingTicketType::query()->create([
            'booking_event_id' => $event->id,
            'name' => 'Standard',
            'price' => 50000,
            'quantity_total' => 10,
            'quantity_sold' => 1,
            'min_per_order' => 1,
            'max_per_order' => 10,
            'is_active' => true,
            'position' => 0,
        ]);

        $order = BookingTicketOrder::query()->create([
            'booking_event_id' => $event->id,
            'user_id' => $user->id,
            'reference' => 'ORD-'.Str::upper(Str::random(10)),
            'status' => BookingTicketOrder::STATUS_PAID,
            'payment_status' => BookingTicketOrder::PAYMENT_PAID,
            'subtotal' => 50000,
            'service_fee' => 0,
            'total' => 50000,
            'currency' => 'ATT',
        ]);

        return BookingTicket::query()->create([
            'booking_ticket_order_id' => $order->id,
            'booking_ticket_type_id' => $type->id,
            'booking_event_id' => $event->id,
            'user_id' => $user->id,
            'code' => 'TK'.Str::upper(Str::random(16)),
            'attendee_name' => $user->name,
            'status' => BookingTicket::STATUS_VALID,
            'issued_at' => now(),
        ]);
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'live-'.Str::lower(Str::random(8)).'@example.com',
        ], $attributes));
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
