<?php

namespace Tests\Feature;

use App\Modules\Integrations\Outbox\Models\OutboxEvent;
use App\Modules\Integrations\Outbox\Outbox;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Events\UserRegistered;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OutboxRelayTest extends TestCase
{
    use RefreshDatabase;

    private function fakeWebhook(): void
    {
        config([
            'services.webhooks.endpoints' => [[
                'url' => 'https://hooks.example.test/atutu',
                'secret' => 'top-secret',
                'events' => ['*'],
            ]],
        ]);

        Http::fake([
            'hooks.example.test/*' => Http::response(['ok' => true], 200),
        ]);
    }

    private function enableOutbox(bool $inline): void
    {
        config()->set('atutu.outbox.enabled', true);
        config()->set('atutu.outbox.inline', $inline);
    }

    public function test_no_event_is_lost_when_the_queue_is_stopped_and_restarted(): void
    {
        $this->fakeWebhook();
        $this->enableOutbox(inline: false);

        $user = User::factory()->create();

        app(NotificationService::class)->notify(
            $user,
            'order.paid',
            'Order AT-100 confirmed',
            'We received your payment.',
            ['order_id' => 55],
        );

        // The event is durably recorded but nothing has been delivered yet:
        // this is the "queue stopped" state.
        $this->assertDatabaseHas('outbox_events', [
            'event' => 'order.paid',
            'status' => OutboxEvent::STATUS_PENDING,
        ]);
        $this->assertSame(0, DB::connection('business')->table('webhook_deliveries')->count());
        Http::assertNothingSent();

        // The relay comes back (restart) and drains the durable row.
        $this->artisan('outbox:relay')->assertExitCode(0);

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'order.paid',
            'status' => 'delivered',
        ], 'business');
        $this->assertDatabaseHas('outbox_events', [
            'event' => 'order.paid',
            'status' => OutboxEvent::STATUS_PUBLISHED,
        ]);
        Http::assertSent(fn ($request) => $request->hasHeader('X-Atutu-Event', 'order.paid'));
    }

    public function test_inline_drain_preserves_synchronous_delivery(): void
    {
        $this->fakeWebhook();
        $this->enableOutbox(inline: true);

        $user = User::factory()->create();

        app(NotificationService::class)->notify($user, 'order.paid', 'Paid', 'Thanks', ['order_id' => 9]);

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'order.paid',
            'status' => 'delivered',
        ], 'business');
        $this->assertDatabaseHas('outbox_events', [
            'event' => 'order.paid',
            'status' => OutboxEvent::STATUS_PUBLISHED,
        ]);
    }

    public function test_outbox_is_disabled_by_default(): void
    {
        $this->fakeWebhook();

        $user = User::factory()->create();

        app(NotificationService::class)->notify($user, 'order.paid', 'Paid', 'Thanks', ['order_id' => 9]);

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'order.paid',
            'status' => 'delivered',
        ], 'business');
        $this->assertSame(0, OutboxEvent::query()->count());
    }

    public function test_dedicated_listeners_record_to_the_outbox(): void
    {
        $this->fakeWebhook();
        $this->enableOutbox(inline: false);

        $user = User::factory()->create();

        event(new UserRegistered($user));

        $this->assertDatabaseHas('outbox_events', [
            'event' => 'user.registered',
            'status' => OutboxEvent::STATUS_PENDING,
        ]);
        $this->assertSame(0, DB::connection('business')->table('webhook_deliveries')->count());

        $this->artisan('outbox:relay')->assertExitCode(0);

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'user.registered',
            'status' => 'delivered',
        ], 'business');
    }

    public function test_recording_rolls_back_with_the_business_transaction(): void
    {
        $this->enableOutbox(inline: false);
        $outbox = app(Outbox::class);

        DB::beginTransaction();
        $outbox->record('order.paid', ['order_id' => 9]);
        $this->assertSame(1, OutboxEvent::query()->count());
        DB::rollBack();

        $this->assertSame(0, OutboxEvent::query()->count());
    }

    public function test_a_failed_publish_is_retried_with_backoff_then_marked_failed(): void
    {
        config()->set('atutu.outbox.max_attempts', 3);
        config()->set('atutu.outbox.backoff', 30);
        $outbox = app(Outbox::class);

        $event = $outbox->record('order.paid', ['order_id' => 1]);

        $claimed = $outbox->claim(10);
        $this->assertCount(1, $claimed);
        $this->assertSame(OutboxEvent::STATUS_PUBLISHING, $claimed[0]->status);

        $outbox->markFailed($claimed[0], 'boom');
        $event->refresh();
        $this->assertSame(OutboxEvent::STATUS_PENDING, $event->status);
        $this->assertSame(1, $event->attempts);

        // Not due yet during the backoff window.
        $this->assertCount(0, $outbox->claim(10));

        $this->travelTo(now()->addSeconds(31));
        $claimed = $outbox->claim(10);
        $this->assertCount(1, $claimed);
        $outbox->markFailed($claimed[0], 'boom');
        $event->refresh();
        $this->assertSame(2, $event->attempts);

        $this->travelTo(now()->addSeconds(61));
        $claimed = $outbox->claim(10);
        $this->assertCount(1, $claimed);
        $outbox->markFailed($claimed[0], 'boom');
        $event->refresh();
        $this->assertSame(OutboxEvent::STATUS_FAILED, $event->status);
        $this->assertSame(3, $event->attempts);

        // Terminal failures are never claimed again.
        $this->travelTo(now()->addSeconds(3600));
        $this->assertCount(0, $outbox->claim(10));
    }

    public function test_a_crashed_publishing_lease_is_reclaimed(): void
    {
        $outbox = app(Outbox::class);

        $event = $outbox->record('order.paid', []);

        $claimed = $outbox->claim(10);
        $this->assertCount(1, $claimed);
        $this->assertSame(OutboxEvent::STATUS_PUBLISHING, $claimed[0]->status);

        // The worker dies mid-publish: the row stays leased and is not
        // double-claimed while the lease is live.
        $this->assertCount(0, $outbox->claim(10));

        // Once the lease expires the row is recoverable.
        $this->travelTo(now()->addSeconds(61));
        $reclaimed = $outbox->claim(10);
        $this->assertCount(1, $reclaimed);
        $this->assertSame($event->id, $reclaimed[0]->id);
    }
}
