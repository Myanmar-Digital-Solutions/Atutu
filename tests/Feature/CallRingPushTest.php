<?php

namespace Tests\Feature;

use App\Modules\Calls\Events\CallStarted;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Integrations\Listeners\SendPushOnCallStarted;
use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Drivers\FcmPushSender;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CallRingPushTest extends TestCase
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
                $this->sends[] = compact('tokens', 'title', 'body', 'data', 'options');
            }
        };

        $this->app->instance(PushSender::class, $sender);

        return $sender;
    }

    private function ringingCall(string $media = Call::MEDIA_VIDEO): Call
    {
        $caller = User::factory()->create(['name' => 'Aung']);
        $callee = User::factory()->create(['name' => 'Kyaw', 'push_notifications' => true]);

        $conversation = Conversation::create([
            'type' => 'direct',
            'created_by' => $caller->id,
            'direct_key' => Conversation::directKeyFor($caller->id, $callee->id),
        ]);
        $conversation->participants()->attach([$caller->id, $callee->id]);

        $call = Call::create([
            'conversation_id' => $conversation->id,
            'type' => Call::TYPE_DIRECT,
            'caller_id' => $caller->id,
            'callee_id' => $callee->id,
            'status' => Call::STATUS_RINGING,
            'media' => $media,
        ]);
        $call->participants()->attach([
            $caller->id => ['status' => Call::PARTICIPANT_JOINED, 'joined_at' => now()],
            $callee->id => ['status' => Call::PARTICIPANT_INVITED, 'joined_at' => null],
        ]);

        DeviceToken::create([
            'user_id' => $callee->id,
            'token' => 'callee-token',
            'platform' => 'android',
        ]);

        return $call->fresh(['caller', 'conversation', 'participants']);
    }

    public function test_a_ring_is_asked_for_on_the_calls_channel_and_expires_with_the_ring(): void
    {
        config(['atutu.calls.ringing_timeout' => 45]);
        $push = $this->recordingSender();
        $call = $this->ringingCall();

        $this->app->make(SendPushOnCallStarted::class)->handle(new CallStarted($call));

        $this->assertCount(1, $push->sends);
        $send = $push->sends[0];

        $this->assertSame(['callee-token'], $send['tokens']);
        $this->assertSame('Incoming call', $send['title']);
        $this->assertSame('Aung is calling you.', $send['body']);
        $this->assertSame([
            'type' => 'call',
            'call_id' => $call->id,
            'conversation_id' => $call->conversation_id,
            'call_type' => Call::TYPE_DIRECT,
            'media' => Call::MEDIA_VIDEO,
            'caller_id' => (string) $call->caller_id,
        ], $send['data']);
        $this->assertSame('calls', $send['options']['channel_id']);
        $this->assertSame('call-'.$call->id, $send['options']['collapse_key']);
        $this->assertSame('call-'.$call->id, $send['options']['tag']);
        $this->assertSame('max', $send['options']['notification_priority']);
        $this->assertSame(45, $send['options']['ttl']);
    }

    public function test_the_channel_and_lifetime_reach_the_fcm_request_that_a_phone_actually_gets(): void
    {
        $this->configureFcm();
        $call = $this->ringingCall(Call::MEDIA_AUDIO);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.test',
                'expires_in' => 3600,
            ]),
            'https://fcm.googleapis.com/*' => Http::response(['name' => 'projects/atutu-test/messages/1'], 200),
        ]);

        $this->app->make(SendPushOnCallStarted::class)->handle(new CallStarted($call));

        $sent = Http::recorded(fn ($request) => str_starts_with($request->url(), 'https://fcm.googleapis.com/'))
            ->map(fn ($pair) => $pair[0])
            ->last();

        $this->assertNotNull($sent, 'no FCM request was made.');
        $message = $sent->data()['message'];

        $this->assertSame('callee-token', $message['token']);
        $this->assertSame([
            'priority' => 'high',
            'notification' => [
                'channel_id' => 'calls',
                'tag' => 'call-'.$call->id,
                'notification_priority' => 'max',
            ],
            'collapse_key' => 'call-'.$call->id,
            'ttl' => '90s',
        ], $message['android']);
        $this->assertSame('call-'.$call->id, $message['apns']['headers']['apns-collapse-id']);
        $this->assertSame('10', $message['apns']['headers']['apns-priority']);
        $this->assertSame('alert', $message['apns']['headers']['apns-push-type']);
        $this->assertSame('audio', $message['data']['media']);
        $this->assertSame((string) $call->id, $message['data']['call_id']);
    }

    public function test_a_message_push_that_asks_for_nothing_keeps_the_plain_payload(): void
    {
        $this->configureFcm();

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.test',
                'expires_in' => 3600,
            ]),
            'https://fcm.googleapis.com/*' => Http::response(['name' => 'projects/atutu-test/messages/1'], 200),
        ]);

        (new FcmPushSender)->send(['plain-token'], 'New message', 'Body', ['type' => 'message']);

        $message = Http::recorded(fn ($request) => str_starts_with($request->url(), 'https://fcm.googleapis.com/'))
            ->map(fn ($pair) => $pair[0])
            ->first()
            ->data()['message'];

        $this->assertSame(['priority' => 'high'], $message['android']);
        $this->assertSame(['aps' => ['sound' => 'default']], $message['apns']['payload']);
        $this->assertArrayNotHasKey('collapse_key', $message['android']);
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
