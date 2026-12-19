<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Integrations\Listeners\SendPushOnMessageSent;
use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Drivers\FcmPushSender;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Integrations\Push\PushManager;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PushHardeningTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{sends: list<array<string, mixed>>}
     */
    private function recordingSender(): PushSender
    {
        $sender = new class implements PushSender
        {
            /** @var list<array<string, mixed>> */
            public array $sends = [];

            public function send(array $tokens, string $title, string $body, array $data = [], array $options = []): void
            {
                $this->sends[] = [
                    'tokens' => $tokens,
                    'title' => $title,
                    'body' => $body,
                    'data' => $data,
                ];
            }
        };

        $this->app->instance(PushSender::class, $sender);

        return $sender;
    }

    private function conversation(User $sender, array $peers, string $type = 'group'): Conversation
    {
        $peerIds = array_map(fn (User $user) => $user->id, $peers);
        $conversation = Conversation::create([
            'type' => $type,
            'title' => $type === 'group' ? 'Team' : null,
            'direct_key' => $type === 'direct'
                ? Conversation::directKeyFor($sender->id, $peerIds[0])
                : null,
            'created_by' => $sender->id,
        ]);

        $conversation->participants()->attach([$sender->id, ...$peerIds]);

        return $conversation;
    }

    private function message(Conversation $conversation, User $sender, string $body): Message
    {
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $sender->id,
            'body' => $body,
            'type' => 'text',
        ]);
        $conversation->forceFill([
            'last_message_id' => $message->id,
            'last_message_at' => now(),
        ])->save();

        return $message;
    }

    public function test_push_preferences_mutes_and_previews_are_respected(): void
    {
        $sender = User::factory()->create(['name' => 'Me']);
        $preview = User::factory()->create(['name' => 'Preview']);
        $hidden = User::factory()->create(['name' => 'Hidden', 'push_previews' => false]);
        $silent = User::factory()->create(['name' => 'Silent', 'push_notifications' => false]);
        $muted = User::factory()->create(['name' => 'Muted']);

        $conversation = $this->conversation($sender, [$preview, $hidden, $silent, $muted]);
        $conversation->participants()->updateExistingPivot($muted->id, [
            'muted_until' => Carbon::now()->addHour(),
        ]);

        foreach ([
            [$preview, 'token-preview'],
            [$hidden, 'token-hidden'],
            [$silent, 'token-silent'],
            [$muted, 'token-muted'],
        ] as [$user, $token]) {
            DeviceToken::create([
                'user_id' => $user->id,
                'token' => $token,
                'platform' => 'android',
            ]);
        }

        $push = $this->recordingSender();
        $message = $this->message($conversation, $sender, 'Hello team');

        $this->app->make(SendPushOnMessageSent::class)->handle(new MessageSent($message));

        $this->assertCount(2, $push->sends);

        $previewSend = collect($push->sends)->first(
            fn (array $send) => $send['tokens'] === ['token-preview'],
        );
        $hiddenSend = collect($push->sends)->first(
            fn (array $send) => $send['tokens'] === ['token-hidden'],
        );

        $this->assertNotNull($previewSend);
        $this->assertSame('Me: Hello team', $previewSend['body']);
        $this->assertSame('Team', $previewSend['title']);

        $this->assertNotNull($hiddenSend);
        $this->assertSame('New messages', $hiddenSend['body']);

        $this->assertNull(collect($push->sends)->first(
            fn (array $send) => $send['tokens'] === ['token-silent'],
        ));
        $this->assertNull(collect($push->sends)->first(
            fn (array $send) => $send['tokens'] === ['token-muted'],
        ));
    }

    public function test_push_preferences_can_be_updated_through_the_profile(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->patchJson('/api/me', [
            'push_notifications' => false,
            'push_previews' => false,
        ])
            ->assertOk()
            ->assertJsonPath('push_notifications', false)
            ->assertJsonPath('push_previews', false);

        $this->assertFalse($user->fresh()->push_notifications);
        $this->assertFalse($user->fresh()->push_previews);
    }

    public function test_fcm_removes_unregistered_tokens(): void
    {
        $this->configureFcm();

        $user = User::factory()->create();
        DeviceToken::create([
            'user_id' => $user->id,
            'token' => 'stale-token',
            'platform' => 'android',
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.test',
                'expires_in' => 3600,
            ]),
            'https://fcm.googleapis.com/*' => Http::response([
                'error' => [
                    'status' => 'NOT_FOUND',
                    'details' => [['errorCode' => 'UNREGISTERED']],
                ],
            ], 404),
        ]);

        (new FcmPushSender)->send(['stale-token'], 'Title', 'Body');

        $this->assertDatabaseMissing('device_tokens', ['token' => 'stale-token']);
    }

    public function test_fcm_tracks_success_and_transient_failures(): void
    {
        $this->configureFcm();

        $user = User::factory()->create();
        $good = DeviceToken::create([
            'user_id' => $user->id,
            'token' => 'good-token',
            'platform' => 'android',
        ]);
        $flaky = DeviceToken::create([
            'user_id' => $user->id,
            'token' => 'flaky-token',
            'platform' => 'android',
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.test',
                'expires_in' => 3600,
            ]),
            'https://fcm.googleapis.com/*' => function ($request) {
                $token = $request->data()['message']['token'] ?? null;

                return $token === 'good-token'
                    ? Http::response(['name' => 'projects/test/messages/1'], 200)
                    : Http::response(['error' => ['status' => 'INTERNAL']], 500);
            },
        ]);

        (new FcmPushSender)->send(['good-token', 'flaky-token'], 'Title', 'Body');

        $this->assertNotNull($good->fresh()->last_sent_at);
        $this->assertNull($flaky->fresh()->last_sent_at);
        $this->assertSame('INTERNAL', $flaky->fresh()->last_error);
        $this->assertNotNull($flaky->fresh()->last_error_at);
    }

    public function test_the_manager_keeps_one_fcm_client_until_the_credentials_change(): void
    {
        $this->configureFcm();

        $tokenExchanges = 0;

        Http::fake([
            'https://oauth2.googleapis.com/token' => function () use (&$tokenExchanges) {
                $tokenExchanges++;

                return Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]);
            },
            'https://fcm.googleapis.com/*' => Http::response(['name' => 'projects/atutu-test/messages/1'], 200),
        ]);

        $manager = new PushManager('fcm');
        $manager->send(['token-a'], 'Title', 'Body');
        $manager->send(['token-b'], 'Title', 'Body');

        $this->assertSame(1, $tokenExchanges, 'Each batch re-minted the OAuth token.');

        $rotated = json_decode((string) config('services.push.fcm.credentials_json'), true);
        $rotated['client_email'] = 'push-rotated@atutu.test';
        config(['services.push.fcm.credentials_json' => json_encode($rotated)]);

        $manager->send(['token-c'], 'Title', 'Body');

        $this->assertSame(2, $tokenExchanges, 'A rotated service account was not picked up.');
    }

    private function configureFcm(): void
    {
        $config = tempnam(sys_get_temp_dir(), 'atutu-openssl').'.cnf';
        file_put_contents(
            $config,
            "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n",
        );

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config' => $config,
        ]);

        $this->assertNotFalse($key, 'Unable to generate a test RSA key.');

        openssl_pkey_export($key, $privateKey, null, ['config' => $config]);
        @unlink($config);

        config([
            'services.push.driver' => 'fcm',
            'services.push.fcm.credentials_json' => json_encode([
                'project_id' => 'atutu-test',
                'client_email' => 'push@atutu.test',
                'private_key' => $privateKey,
            ]),
            'services.push.fcm.credentials_path' => null,
        ]);
    }
}
