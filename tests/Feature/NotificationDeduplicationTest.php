<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class NotificationDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return object{sent: array<int, array<string, mixed>>}
     */
    private function fakePush(): object
    {
        $fake = new class implements PushSender
        {
            /** @var list<array{tokens: list<string>, title: string, body: string, data: array<string, string|int>}> */
            public array $sent = [];

            public function send(array $tokens, string $title, string $body, array $data = [], array $options = []): void
            {
                $this->sent[] = compact('tokens', 'title', 'body', 'data');
            }
        };

        $this->app->instance(PushSender::class, $fake);

        return $fake;
    }

    private function deviceFor(User $user, string $token): void
    {
        DeviceToken::query()->create([
            'user_id' => $user->id,
            'token' => $token,
            'platform' => 'android',
        ]);
    }

    private function inboxCount(User $user): int
    {
        return UserNotification::query()->where('user_id', $user->id)->count();
    }

    public function test_repeating_the_same_notification_pushes_only_once(): void
    {
        $push = $this->fakePush();
        $user = User::factory()->create();
        $this->deviceFor($user, 'fcm-token-1');

        $service = app(NotificationService::class);

        $first = $service->notify($user, 'order.paid', 'Order AT-100 confirmed', 'We received your payment.', ['order_id' => 55]);
        $second = $service->notify($user, 'order.paid', 'Order AT-100 confirmed', 'We received your payment.', ['order_id' => 55]);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $this->inboxCount($user));
        $this->assertCount(1, $push->sent);
    }

    public function test_a_different_event_is_still_delivered(): void
    {
        $push = $this->fakePush();
        $user = User::factory()->create();
        $this->deviceFor($user, 'fcm-token-1');

        $service = app(NotificationService::class);

        $service->notify($user, 'order.paid', 'Order AT-100 confirmed', 'We received your payment.', ['order_id' => 55]);
        $again = $service->notify($user, 'order.paid', 'Order AT-101 confirmed', 'We received your payment.', ['order_id' => 56]);

        $this->assertNotNull($again);
        $this->assertSame(2, $this->inboxCount($user));
        $this->assertCount(2, $push->sent);
    }

    public function test_payload_key_order_does_not_split_one_event_into_two_deliveries(): void
    {
        $user = User::factory()->create();

        $service = app(NotificationService::class);

        $first = $service->notify($user, 'order.paid', 'Order AT-100 confirmed', 'We received your payment.', ['order_id' => 55, 'amount' => 9000]);
        $again = $service->notify($user, 'order.paid', 'Order AT-100 confirmed', 'We received your payment.', ['amount' => 9000, 'order_id' => 55]);

        $this->assertNotNull($first);
        $this->assertSame($first->id, $again?->id);
        $this->assertSame(1, $this->inboxCount($user));
    }

    public function test_bulk_delivery_only_reaches_recipients_that_have_not_seen_it(): void
    {
        $push = $this->fakePush();
        $early = User::factory()->create();
        $alsoEarly = User::factory()->create();
        $newcomer = User::factory()->create();
        $this->deviceFor($early, 'token-early');
        $this->deviceFor($alsoEarly, 'token-also-early');
        $this->deviceFor($newcomer, 'token-newcomer');

        $service = app(NotificationService::class);

        $this->assertSame(2, $service->notifyMany([$early->id, $alsoEarly->id], 'promo', 'Winter sale', 'Up to 40 percent off.'));

        $reached = $service->notifyMany([$early->id, $alsoEarly->id, $newcomer->id], 'promo', 'Winter sale', 'Up to 40 percent off.');

        $this->assertSame(1, $reached);
        $this->assertCount(2, $push->sent);
        $this->assertSame(['token-newcomer'], $push->sent[1]['tokens']);

        foreach ([$early, $alsoEarly, $newcomer] as $user) {
            $this->assertSame(1, $this->inboxCount($user));
        }
    }

    public function test_identical_reminders_arrive_again_the_next_day(): void
    {
        $user = User::factory()->create();
        $service = app(NotificationService::class);

        Carbon::setTestNow('2027-04-08 09:00:00');
        $service->notify($user, 'membership.expiring', 'Membership ends soon', 'Renew to keep your plan.');

        Carbon::setTestNow('2027-04-09 09:00:00');
        $again = $service->notify($user, 'membership.expiring', 'Membership ends soon', 'Renew to keep your plan.');

        $this->assertNotNull($again);
        $this->assertSame(2, $this->inboxCount($user));
    }

    public function test_an_explicit_key_folds_repeats_beyond_the_day_window(): void
    {
        $user = User::factory()->create();
        $service = app(NotificationService::class);

        Carbon::setTestNow('2027-04-08 09:00:00');
        $first = $service->notify($user, 'invoice.paid', 'Invoice AT-9 is paid', 'Receipt is in your inbox.', [], 'invoice:9');

        Carbon::setTestNow('2027-04-12 09:00:00');
        $again = $service->notify($user, 'invoice.paid', 'Invoice AT-9 is paid', 'Receipt is in your inbox.', [], 'invoice:9');

        $this->assertNotNull($first);
        $this->assertSame($first->id, $again?->id);
        $this->assertSame(1, $this->inboxCount($user));
    }

    public function test_a_replayed_message_event_leaves_one_inbox_row(): void
    {
        $sender = User::factory()->create(['name' => 'Sender']);
        $recipient = User::factory()->create();

        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($sender->id, $recipient->id),
            'created_by' => $sender->id,
        ]);
        $conversation->participants()->attach([$sender->id, $recipient->id]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $sender->id,
            'body' => 'Are you free?',
            'type' => 'text',
        ]);

        MessageSent::dispatch($message);
        MessageSent::dispatch($message);

        $this->assertSame(1, $this->inboxCount($recipient));
    }

    public function test_a_repeated_direct_notice_pushes_only_once(): void
    {
        $push = $this->fakePush();
        $admin = User::factory()->admin()->create(['email' => 'admin@atutu.test', 'password' => 'secret-pass']);
        $member = User::factory()->create();
        $this->deviceFor($member, 'member-token');

        $payload = [
            'audience' => 'user',
            'user_id' => $member->id,
            'type' => 'admin.direct',
            'title' => 'Just for you',
        ];

        $this->actingAs($admin)
            ->post(route('admin.notifications.broadcast'), $payload)
            ->assertRedirect();

        // The double-submit middleware only covers ten seconds of clicking; this
        // clears it so the test proves the inbox key is what stops a second push.
        Cache::flush();

        $this->actingAs($admin)
            ->post(route('admin.notifications.broadcast'), $payload)
            ->assertRedirect()
            ->assertSessionHas('status', 'Everyone in that audience already has this notification today, so nothing was pushed again.');

        $this->assertSame(1, $this->inboxCount($member));
        $this->assertCount(1, $push->sent);
    }

    public function test_a_double_clicked_broadcast_pushes_only_once(): void
    {
        $push = $this->fakePush();
        $admin = User::factory()->admin()->create(['email' => 'admin@atutu.test', 'password' => 'secret-pass']);
        $member = User::factory()->create();
        $this->deviceFor($member, 'member-token');

        $payload = [
            'audience' => 'all',
            'type' => 'admin.maintenance',
            'title' => 'Scheduled maintenance',
            'body' => 'The app will be read-only tonight.',
        ];

        $this->actingAs($admin)
            ->post(route('admin.notifications.broadcast'), $payload)
            ->assertRedirect();

        Cache::flush();

        $this->actingAs($admin)
            ->post(route('admin.notifications.broadcast'), $payload)
            ->assertRedirect()
            ->assertSessionHas('status', 'Everyone in that audience already has this notification today, so nothing was pushed again.');

        $this->assertSame(1, $this->inboxCount($member));
        $this->assertCount(1, $push->sent);
    }
}
