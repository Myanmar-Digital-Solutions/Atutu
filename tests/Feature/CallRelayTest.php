<?php

namespace Tests\Feature;

use App\Modules\Calls\Support\TurnCredentials;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CallRelayTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a-renamed-realm-secret';

    private const ADMIN_SECRET = 'a-secret-saved-from-the-screen';

    private function relay(array $config = []): void
    {
        $this->app['config']->set('atutu.calls', array_merge([
            'enabled' => true,
            'video_enabled' => true,
            'recording' => ['enabled' => false],
            'ringing_timeout' => 90,
            'max_duration_minutes' => 0,
            'stun_urls' => 'stun:stun.example:19302',
            'turn_url' => 'turn:relay.example:3478,turns:relay.example:5349?transport=tcp',
            'turn_username' => '',
            'turn_password' => '',
            'turn_secret' => self::SECRET,
            'turn_ttl' => 1800,
            'force_relay' => false,
        ], $config));
    }

    public function test_a_minted_credential_is_signed_the_way_a_rotating_turn_secret_verifies_it(): void
    {
        $this->relay();
        $user = User::factory()->create();

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/calls/ice-credentials')
            ->assertOk()
            ->assertJsonPath('data.ice_transport_policy', 'all');

        $turn = collect($response->json('data.ice_servers'))
            ->firstWhere('username', '!=', null);

        $this->assertNotNull($turn, 'the relay entry lost its credential');
        $this->assertSame(
            ['turn:relay.example:3478', 'turns:relay.example:5349?transport=tcp'],
            $turn['urls'],
        );
        $this->assertMatchesRegularExpression('/^\d+:user-'.$user->id.'$/', $turn['username']);
        $this->assertSame(
            base64_encode(hash_hmac('sha1', $turn['username'], self::SECRET, true)),
            $turn['credential'],
        );

        $expiresAt = $response->json('data.expires_at');
        $this->assertIsInt($expiresAt);
        $this->assertEqualsWithDelta(time() + 1800, $expiresAt, 5);
        $this->assertEqualsWithDelta(1800, $response->json('data.ttl'), 5);
    }

    public function test_the_web_page_reads_the_unwrapped_shape_it_parses(): void
    {
        $this->relay();

        Sanctum::actingAs(User::factory()->create());

        // public/web/app.js calls the versionless group and reads the keys off the
        // top level, so an envelope here would silently mean "no relay".
        $body = $this->getJson('/api/calls/ice-credentials')->assertOk()->json();
        $this->assertArrayNotHasKey('data', $body);
        $this->assertArrayHasKey('ice_servers', $body);
        $this->assertSame('all', $body['ice_transport_policy']);
        $this->assertIsInt($body['expires_at']);

        $this->assertTrue(
            $this->getJson('/api/app/config')->assertOk()->json('calls.relay_available'),
            'the bootstrap the page loads did not advertise the relay'
        );
    }

    public function test_a_relay_saved_on_the_admin_screen_mints_a_credential_coturn_accepts(): void
    {
        // The screen stores the realm secret encrypted, so an undecrypted value would
        // silently produce credentials coturn rejects on every call.
        app(SettingsRepository::class)->setMany([
            'calls.turn_url' => 'turn:relay.admin.test:3478',
            'calls.turn_secret' => SettingsRepository::encryptSecret(self::ADMIN_SECRET),
            'calls.turn_ttl' => 900,
        ]);
        app(SettingsConfigurator::class)->apply();

        Sanctum::actingAs($user = User::factory()->create());
        $response = $this->getJson('/api/v1/calls/ice-credentials')->assertOk();

        $turn = collect($response->json('data.ice_servers'))->firstWhere('username', '!=', null);

        $this->assertNotNull($turn, 'the admin-saved relay never reached the client');
        $this->assertSame(
            base64_encode(hash_hmac('sha1', $turn['username'], self::ADMIN_SECRET, true)),
            $turn['credential'],
        );
        $this->assertEqualsWithDelta(900, $response->json('data.ttl'), 5);
        $this->assertTrue(
            $this->getJson('/api/v1/app/config')->assertOk()->json('data.calls.relay_available')
        );
    }

    public function test_the_stun_entry_arrives_before_the_relay_so_a_client_can_prefer_direct(): void
    {
        $this->relay();

        Sanctum::actingAs(User::factory()->create());
        $servers = $this->getJson('/api/v1/calls/ice-credentials')
            ->assertOk()
            ->json('data.ice_servers');

        $this->assertSame(['urls' => ['stun:stun.example:19302']], $servers[0]);
        $this->assertCount(2, $servers);
    }

    public function test_the_public_bootstrap_advertises_a_relay_without_revealing_a_credential(): void
    {
        $this->relay();

        Sanctum::actingAs(User::factory()->create());
        $calls = $this->getJson('/api/v1/app/config')->assertOk()->json('data.calls');

        $this->assertTrue($calls['relay_available']);
        $this->assertSame([['urls' => ['stun:stun.example:19302']]], $calls['ice_servers']);
    }

    public function test_a_relay_that_cannot_rotate_still_bootstraps_a_client_without_the_endpoint(): void
    {
        $this->relay(['turn_secret' => '', 'turn_username' => 'atutu', 'turn_password' => 'permanent']);

        Sanctum::actingAs(User::factory()->create());
        $servers = $this->getJson('/api/v1/app/config')->assertOk()->json('data.calls.ice_servers');

        $this->assertCount(2, $servers);
        $this->assertSame('atutu', $servers[1]['username']);
        $this->assertSame('permanent', $servers[1]['credential']);
    }

    public function test_static_credentials_are_still_served_for_a_relay_that_cannot_rotate(): void
    {
        $this->relay(['turn_secret' => '', 'turn_username' => 'atutu', 'turn_password' => 'permanent']);

        Sanctum::actingAs(User::factory()->create());
        $response = $this->getJson('/api/v1/calls/ice-credentials')
            ->assertOk()
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('data.ttl', null);

        $turn = collect($response->json('data.ice_servers'))
            ->firstWhere('username', 'atutu');

        $this->assertNotNull($turn);
        $this->assertSame('permanent', $turn['credential']);
    }

    public function test_a_platform_without_a_relay_says_so_rather_than_handing_out_stun_only(): void
    {
        $this->relay(['turn_url' => '']);
        $user = User::factory()->create();

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/calls/ice-credentials')
            ->assertServiceUnavailable()
            ->assertJsonPath('error.code', 'relay_unavailable');
    }

    public function test_force_relay_is_passed_to_the_client_that_has_to_honour_it(): void
    {
        $this->relay(['force_relay' => true]);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/calls/ice-credentials')
            ->assertOk()
            ->assertJsonPath('data.ice_transport_policy', 'relay');
    }

    public function test_an_absurd_lifetime_cannot_outlive_a_call_or_expire_mid_handshake(): void
    {
        $relay = new TurnCredentials;

        $this->app['config']->set('atutu.calls.turn_ttl', 5);
        $this->assertSame(60, $relay->ttl());

        $this->app['config']->set('atutu.calls.turn_ttl', 999_999);
        $this->assertSame(86_400, $relay->ttl());

        // Clearing the field on the admin screen stores null, not "no lifetime".
        $this->app['config']->set('atutu.calls.turn_ttl', null);
        $this->assertSame(3600, $relay->ttl());
    }

    public function test_an_unauthenticated_reader_cannot_obtain_a_credential(): void
    {
        $this->relay();

        $this->getJson('/api/v1/calls/ice-credentials')->assertUnauthorized();
    }
}
