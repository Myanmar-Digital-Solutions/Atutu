<?php

namespace Tests\Feature;

use App\Modules\Integrations\Console\Commands\GenerateWebPushKeys;
use App\Modules\Integrations\Push\Contracts\BrowserPushSender;
use App\Modules\Integrations\Push\Jobs\SendWebPushNotification;
use App\Modules\Integrations\Push\Models\WebPushSubscription;
use App\Modules\Integrations\Push\VapidKeys;
use App\Modules\Integrations\Push\WebPushSender;
use App\Modules\Notifications\Events\NotificationCreated;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class WebPushTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://push.example.test/push/abc';

    /** Base64url text the validator accepts; encrypting to it needs a real point. */
    private const P256 = 'BP0D3NCVh7yWSekj7z9K4DGkXyTXLBtU5kR4jFHqwtmTmJTL_gkdcYkx5cT9FydkkYlJ8bGzXKz1pYhqDcpJaDk';

    private const AUTH = 'VqT6IKy8m9pAtYdAFqToVg';

    private string $keysPath = '';

    /** @var list<array<string, mixed>> */
    private array $history = [];

    protected function tearDown(): void
    {
        if ($this->keysPath !== '') {
            foreach (glob($this->keysPath.'/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->keysPath);
        }

        parent::tearDown();
    }

    /**
     * @return array{endpoint: string, p256: string, auth: string}
     */
    private function subscription(string $endpoint = self::ENDPOINT): array
    {
        return [
            'endpoint' => $endpoint,
            'p256' => self::P256,
            'auth' => self::AUTH,
        ];
    }

    /**
     * The keys a browser hands its own service worker. The payload is encrypted to
     * this point, so it has to be a real one; a made-up string fails before the
     * request is ever built.
     *
     * @return array{endpoint: string, p256: string, auth: string}
     */
    private function browserSubscription(string $endpoint = self::ENDPOINT): array
    {
        $point = openssl_pkey_get_details(openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]))['ec'];

        return [
            'endpoint' => $endpoint,
            'p256' => rtrim(strtr(base64_encode("\x04".$point['x'].$point['y']), '+/', '-_'), '='),
            'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
        ];
    }

    /**
     * @param  array{endpoint: string, p256: string, auth: string}  $subscription
     */
    private function store(array $subscription, int $userId): void
    {
        WebPushSubscription::query()->create([
            'user_id' => $userId,
            'endpoint' => $subscription['endpoint'],
            'public_key' => $subscription['p256'],
            'auth_token' => $subscription['auth'],
        ]);
    }

    /**
     * A VAPID pair is the one thing this suite cannot fake: the signature and the
     * encrypted body are only real if OpenSSL built the key. A PHP build without a
     * readable config file cannot do that, so those runs skip.
     */
    private function generateKeysOrSkip(): void
    {
        $this->keysDirectory();

        try {
            VapidKeys::generate();
        } catch (Throwable $exception) {
            $this->markTestSkipped('This PHP build cannot create an EC key: '.$exception->getMessage());
        }
    }

    /**
     * The sender with its transport recorded instead of sent: a real push endpoint
     * belongs to a browser vendor, so the wire format can only be checked here.
     */
    private function recordedSender(int ...$statuses): WebPushSender
    {
        $this->history = [];

        $stack = HandlerStack::create(new MockHandler(array_map(
            static fn (int $status) => new Response($status),
            $statuses,
        )));

        $stack->push(Middleware::history($this->history));

        return new class(new Client(['handler' => $stack])) extends WebPushSender
        {
            public function __construct(private readonly ClientInterface $http)
            {
            }

            protected function client(): ClientInterface
            {
                return $this->http;
            }
        };
    }

    private function keysDirectory(): string
    {
        $this->keysPath = storage_path('app/web-push-test-'.uniqid());

        config(['services.push.web.keys_path' => $this->keysPath]);

        return $this->keysPath;
    }

    /**
     * A pair already on disk, which is what the readers look for. Creating one
     * needs OpenSSL, so tests that only read keys never depend on it.
     */
    private function writeKeyPair(string $publicKey = 'test-vapid-public-key'): void
    {
        $directory = $this->keysDirectory();
        mkdir($directory, 0700, true);
        file_put_contents($directory.'/public.key', $publicKey);
        file_put_contents($directory.'/private.key', 'test-vapid-private-key');
    }

    public function test_a_browser_registers_its_push_subscription_for_the_signed_in_member(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/web-push/subscriptions', $this->subscription())
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('web_push_subscriptions', [
            'id' => $response->json('data.id'),
            'user_id' => $user->id,
            'endpoint' => self::ENDPOINT,
            'public_key' => $this->subscription()['p256'],
            'auth_token' => $this->subscription()['auth'],
        ]);
    }

    public function test_re_registering_an_endpoint_moves_it_to_the_account_now_signed_in(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        Sanctum::actingAs($first);
        $this->postJson('/api/v1/web-push/subscriptions', $this->subscription())->assertCreated();

        Sanctum::actingAs($second);
        $this->postJson('/api/v1/web-push/subscriptions', $this->subscription())->assertCreated();

        $this->assertSame(1, DB::table('web_push_subscriptions')->where('endpoint', self::ENDPOINT)->count());

        $this->assertDatabaseHas('web_push_subscriptions', [
            'user_id' => $second->id,
            'endpoint' => self::ENDPOINT,
        ]);
    }

    public function test_a_push_endpoint_must_be_https_and_its_keys_base64url(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/v1/web-push/subscriptions', $this->subscription('http://push.example.test/x'))
            ->assertUnprocessable();

        $this->assertArrayHasKey('endpoint', (array) $response->json('error.details'));

        $response = $this->postJson('/api/v1/web-push/subscriptions', [
            'endpoint' => 'https://push.example.test/x',
            'p256' => 'not base64 url!',
            'auth' => 'VqT6IKy8m9pAtYdAFqToVg',
        ])->assertUnprocessable();

        $this->assertArrayHasKey('p256', (array) $response->json('error.details'));

        $this->assertDatabaseCount('web_push_subscriptions', 0);
    }

    public function test_unsubscribing_only_removes_rows_the_caller_owning(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $this->store($this->subscription(), (int) $owner->id);

        Sanctum::actingAs($other);

        $this->deleteJson('/api/v1/web-push/subscriptions', ['endpoint' => self::ENDPOINT])
            ->assertOk()
            ->assertJsonPath('data.deleted', 0);

        $this->assertDatabaseHas('web_push_subscriptions', ['user_id' => $owner->id]);

        Sanctum::actingAs($owner);

        $this->deleteJson('/api/v1/web-push/subscriptions', ['endpoint' => self::ENDPOINT])
            ->assertOk()
            ->assertJsonPath('data.deleted', 1);

        $this->assertDatabaseCount('web_push_subscriptions', 0);
    }

    public function test_the_client_config_keeps_push_off_until_a_key_pair_exists(): void
    {
        $this->keysDirectory();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/app/config')
            ->assertOk()
            ->assertJsonPath('data.push.enabled', false)
            ->assertJsonPath('data.push.vapid_public_key', null);
    }

    public function test_the_client_config_hands_the_web_app_the_public_key(): void
    {
        $this->writeKeyPair();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/app/config')
            ->assertOk()
            ->assertJsonPath('data.push.enabled', true)
            ->assertJsonPath('data.push.vapid_public_key', 'test-vapid-public-key');
    }

    public function test_the_sender_signs_the_request_and_prunes_a_dead_endpoint(): void
    {
        $this->generateKeysOrSkip();

        $user = User::factory()->create(['push_notifications' => true]);

        $live = $this->browserSubscription('https://push.example.test/push/live');
        $dead = $this->browserSubscription('https://push.example.test/push/dead');

        $this->store($live, (int) $user->id);
        $this->store($dead, (int) $user->id);

        $this->recordedSender(201, 404)
            ->sendToUsers([(int) $user->id], 'Sender', 'Are you free?', [
                'screen' => 'chat',
                'tag' => 'atutu-notification-7',
            ]);

        $this->assertCount(2, $this->history);

        $request = $this->history[0]['request'];
        $this->assertSame($live['endpoint'], (string) $request->getUri());
        $this->assertStringStartsWith('vapid t=', (string) $request->getHeaderLine('Authorization'));
        $this->assertStringContainsString('k=', (string) $request->getHeaderLine('Authorization'));
        $this->assertSame('aes128gcm', (string) $request->getHeaderLine('Content-Encoding'));
        $this->assertNotSame('', (string) $request->getBody());

        $this->assertNotNull(
            WebPushSubscription::query()->where('endpoint', $live['endpoint'])->value('last_sent_at'),
        );
        $this->assertDatabaseMissing('web_push_subscriptions', ['endpoint' => $dead['endpoint']]);
    }

    public function test_a_member_who_turned_notifications_off_gets_no_browser_push(): void
    {
        $this->generateKeysOrSkip();

        $user = User::factory()->create(['push_notifications' => false]);

        $this->store($this->subscription(), (int) $user->id);

        $this->recordedSender()->sendToUsers([(int) $user->id], 'Sender', 'Are you free?');

        $this->assertSame([], $this->history);
        $this->assertDatabaseHas('web_push_subscriptions', ['endpoint' => self::ENDPOINT]);
    }

    public function test_the_keys_command_keeps_a_pair_it_was_not_asked_to_replace(): void
    {
        $this->writeKeyPair('keep-me-public-key');

        $this->artisan(GenerateWebPushKeys::class)
            ->expectsOutputToContain('already exist')
            ->assertOk();

        $this->assertSame('keep-me-public-key', VapidKeys::publicKey());
    }

    public function test_the_keys_command_writes_a_pair_php_can_build(): void
    {
        $this->keysDirectory();

        if (Artisan::call(GenerateWebPushKeys::class) !== 0) {
            $this->markTestSkipped(
                'This PHP build has no readable OpenSSL config file, so it cannot create an EC key.'
            );
        }

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{40,}$/', (string) VapidKeys::publicKey());
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{40,}$/', (string) VapidKeys::credentials()['privateKey']);
    }

    public function test_an_inbox_row_queues_a_browser_push_that_opens_the_linked_screen(): void
    {
        Bus::fake([SendWebPushNotification::class]);

        $user = User::factory()->create();

        $notification = app(NotificationService::class)->notify(
            $user,
            'message',
            'Sender',
            'Are you free?',
            ['conversation_id' => 12, 'message_id' => 34],
        );

        Bus::assertDispatched(
            SendWebPushNotification::class,
            function (SendWebPushNotification $job) use ($user, $notification) {
                return $job->userIds === [(int) $user->id]
                    && $job->title === 'Sender'
                    && $job->body === 'Are you free?'
                    && $job->data['screen'] === 'chat'
                    && $job->data['conversation_id'] === 12
                    && $job->data['notification_id'] === $notification->id
                    && $job->data['tag'] === 'atutu-notification-'.$notification->id
                    && json_decode((string) $job->data['target'], true)['params']
                        === ['conversation_id' => 12, 'message_id' => 34];
            },
        );
    }

    public function test_a_bulk_ping_without_a_row_queues_no_browser_push(): void
    {
        Bus::fake([SendWebPushNotification::class]);

        event(new NotificationCreated(User::factory()->create()->id));

        Bus::assertNotDispatched(SendWebPushNotification::class);
    }

    public function test_a_failing_push_service_is_logged_instead_of_breaking_the_pipeline(): void
    {
        Log::spy();

        $this->app->instance(BrowserPushSender::class, new class implements BrowserPushSender
        {
            public function sendToUsers(array $userIds, string $title, ?string $body, array $data = []): void
            {
                throw new RuntimeException('The push endpoint refused the request.');
            }
        });

        (new SendWebPushNotification([1], 'Sender', 'Are you free?'))->handle(app(BrowserPushSender::class));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message) => str_contains($message, 'Web push notification failed.'));
    }

    public function test_the_sender_touches_nothing_while_keys_are_missing(): void
    {
        $this->keysDirectory();

        $user = User::factory()->create(['push_notifications' => true]);

        $this->store($this->subscription(), (int) $user->id);

        try {
            app(BrowserPushSender::class)->sendToUsers([(int) $user->id], 'Sender', 'Are you free?');
        } catch (Throwable $exception) {
            $this->fail('A missing key pair must switch push off, not fail: '.$exception->getMessage());
        }

        $this->assertDatabaseHas('web_push_subscriptions', [
            'endpoint' => self::ENDPOINT,
            'last_sent_at' => null,
        ]);
    }
}
