<?php

namespace Tests\Feature;

use App\Modules\Calls\Events\CallAnswered;
use App\Modules\Calls\Events\CallSignal;
use App\Modules\Calls\Events\CallStarted;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Support\CallPath;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The media path label, driven through the signalling that produces it.
 *
 * Each test is one rule of `CallPath`: what counts as proof of one network, what a browser is
 * allowed to hide, which evidence outranks which, and the promise that no raw address is kept.
 */
class CallPathTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_A = '203.0.113.7';

    private const PUBLIC_B = '198.51.100.4';

    private const LAN_ONE = '192.168.4.20';

    private const LAN_TWO = '192.168.4.133';

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([CallStarted::class, CallAnswered::class, CallSignal::class]);
    }

    public function test_host_candidates_on_one_segment_label_the_call_local(): void
    {
        [$callId, $caller, $callee] = $this->ring($this->user(), $this->user());

        $this->fromIp($callee, self::PUBLIC_A)->postJson("/api/calls/{$callId}/accept")->assertOk();
        $this->signal($callee, $callId, self::PUBLIC_A, 'answer', ['sdp' => $this->sdp(self::LAN_ONE)]);
        $this->signal($caller, $callId, self::PUBLIC_A, 'offer', ['sdp' => $this->sdp(self::LAN_TWO)]);

        $call = $this->reload($callId);

        $this->assertSame(CallPath::PATH_LAN, $call->media_path);
        $this->assertSame('candidates', $call->path_source);
        $this->assertTrue($call->isWifiCall());
        $this->assertNull($call->overWifi());
    }

    public function test_one_public_address_is_enough_when_browsers_hide_their_candidates(): void
    {
        [$callId, , $callee] = $this->ring($this->user(), $this->user());

        // Chrome answers with a `*.local` stub, so the LAN addresses never reach the server. The
        // two phones still present one egress address, which is the honest remaining evidence.
        $this->fromIp($callee, self::PUBLIC_A)->postJson("/api/calls/{$callId}/accept")->assertOk();
        $this->signal($callee, $callId, self::PUBLIC_A, 'answer', ['sdp' => $this->sdp('b4a1f.local')]);

        $call = $this->reload($callId);

        $this->assertSame(CallPath::PATH_SAME_NAT, $call->media_path);
        $this->assertSame('egress', $call->path_source);
        $this->assertTrue($call->isWifiCall());
    }

    public function test_two_different_networks_are_never_labelled_local(): void
    {
        [$callId, $caller, $callee] = $this->ring($this->user(), $this->user());

        $this->fromIp($callee, self::PUBLIC_B)->postJson("/api/calls/{$callId}/accept")->assertOk();
        $this->signal($callee, $callId, self::PUBLIC_B, 'answer', ['sdp' => $this->sdp(self::LAN_ONE)]);
        $this->signal($caller, $callId, self::PUBLIC_A, 'offer', ['sdp' => $this->sdp('10.20.30.40')]);

        $call = $this->reload($callId);

        $this->assertSame(CallPath::PATH_REMOTE, $call->media_path);
        $this->assertSame('egress', $call->path_source);
        $this->assertFalse($call->isWifiCall());
    }

    public function test_a_relay_pair_outranks_every_earlier_local_read(): void
    {
        [$callId, $caller, $callee] = $this->ring($this->user(), $this->user());

        $this->fromIp($callee, self::PUBLIC_A)->postJson("/api/calls/{$callId}/accept")->assertOk();
        $this->signal($callee, $callId, self::PUBLIC_A, 'answer', ['sdp' => $this->sdp(self::LAN_ONE)]);
        $this->signal($caller, $callId, self::PUBLIC_A, 'offer', ['sdp' => $this->sdp(self::LAN_TWO)]);

        $this->assertSame(CallPath::PATH_LAN, $this->reload($callId)->media_path);

        // getStats() names TURN as the selected pair, which means the direct route failed.
        $this->signal($caller, $callId, self::PUBLIC_A, 'path', ['pair_type' => CallPath::PAIR_RELAY]);

        $call = $this->reload($callId);

        $this->assertSame(CallPath::PATH_REMOTE, $call->media_path);
        $this->assertSame('stats', $call->path_source);

        // A path report is for the label alone, so it never reaches the other phone.
        Event::assertNotDispatched(
            CallSignal::class,
            fn (CallSignal $event) => $event->call->id === $callId && $event->type === 'path',
        );
    }

    public function test_cellular_on_one_side_stops_the_call_being_called_wifi(): void
    {
        [$callId, , $callee] = $this->ring($this->user(), $this->user());

        $this->fromIp($callee, self::PUBLIC_A)
            ->postJson("/api/calls/{$callId}/accept", ['network_type' => CallPath::IFACE_CELLULAR])
            ->assertOk()
            ->assertJsonPath('media_path', CallPath::PATH_SAME_NAT)
            ->assertJsonPath('over_wifi', false)
            ->assertJsonPath('is_wifi_call', false);

        $this->assertTrue($this->reload($callId)->staysOnLocalNetwork());
    }

    public function test_a_link_local_candidate_is_not_taken_for_a_local_network(): void
    {
        [$callId, $caller, $callee] = $this->ring($this->user(), $this->user());

        $this->fromIp($callee, self::PUBLIC_A)->postJson("/api/calls/{$callId}/accept")->assertOk();
        $this->signal($callee, $callId, self::PUBLIC_A, 'answer', ['sdp' => $this->sdp('169.254.8.19')]);
        $this->signal($caller, $callId, self::PUBLIC_A, 'offer', ['sdp' => $this->sdp('169.254.9.31')]);

        // 169.254/16 is what a browser falls back to when it obfuscates the real address, so the
        // match must not be promoted to a LAN claim; the shared egress still says one network.
        $call = $this->reload($callId);

        $this->assertSame(CallPath::PATH_SAME_NAT, $call->media_path);
        $this->assertSame('egress', $call->path_source);
    }

    public function test_the_callee_is_placed_from_the_last_address_the_platform_saw(): void
    {
        $caller = $this->user();
        $callee = $this->user();

        $this->recordTokenIp($callee, self::PUBLIC_A);

        $callId = $this->ring($caller, $callee)[0];
        $peers = $this->reload($callId)->path_probe['peers'];

        $this->assertSame('device', $peers[$callee->id]['egress_src'] ?? null);
        $this->assertSame(CallPath::PATH_SAME_NAT, $this->reload($callId)->media_path);
        $this->assertSame('device', $this->reload($callId)->path_source);
        $this->assertTrue($this->reload($callId)->isWifiCall());

        // Their real request disagrees with the old address, so the live one wins and the call is
        // not local any more.
        $this->fromIp($callee, self::PUBLIC_B)->postJson("/api/calls/{$callId}/accept")->assertOk();

        $this->assertSame(CallPath::PATH_REMOTE, $this->reload($callId)->media_path);
    }

    public function test_nothing_but_keyed_digests_of_an_address_is_stored(): void
    {
        [$callId, $caller, $callee] = $this->ring($this->user(), $this->user());

        $this->fromIp($callee, self::PUBLIC_A)->postJson("/api/calls/{$callId}/accept")->assertOk();
        $this->signal($callee, $callId, self::PUBLIC_A, 'answer', ['sdp' => $this->sdp(self::LAN_ONE)]);
        $this->signal($caller, $callId, '192.0.2.60', 'offer', ['sdp' => $this->sdp(self::LAN_TWO)]);

        $probe = $this->reload($callId)->path_probe;
        $raw = json_encode($probe);

        foreach ([self::LAN_ONE, self::LAN_TWO, self::PUBLIC_A, '192.0.2.60', '192.168.4'] as $leak) {
            $this->assertStringNotContainsString($leak, $raw, 'A LAN address names a building.');
        }

        $peers = $probe['peers'];

        $this->assertSame(
            hash_hmac('sha256', 'v4:192.168.4', (string) config('app.key')),
            $peers[$callee->id]['subnet'] ?? null,
            'The digest is of the /24, not the host, so nothing narrower than a segment survives.',
        );
        $this->assertSame($peers[$callee->id]['subnet'], $peers[$caller->id]['subnet']);
        $this->assertSame(64, strlen($peers[$caller->id]['subnet']));
        $this->assertSame(CallPath::PATH_LAN, $this->reload($callId)->media_path);
    }

    public function test_a_group_call_spreading_across_two_networks_is_not_local(): void
    {
        $caller = $this->user();
        $first = $this->user();
        $second = $this->user();
        $conversationId = $this->groupConversation($caller, $first, $second);

        Sanctum::actingAs($caller);
        $callId = $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_A])
            ->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        $this->fromIp($first, self::PUBLIC_A)->postJson("/api/calls/{$callId}/accept")->assertOk();
        $this->signal($first, $callId, self::PUBLIC_A, 'answer', ['sdp' => $this->sdp(self::LAN_ONE)]);
        $this->signal($caller, $callId, self::PUBLIC_A, 'offer', ['sdp' => $this->sdp(self::LAN_TWO)]);

        $this->assertSame(CallPath::PATH_LAN, $this->reload($callId)->media_path);

        $this->fromIp($second, self::PUBLIC_B)->postJson("/api/calls/{$callId}/accept")->assertOk();
        $this->signal($second, $callId, self::PUBLIC_B, 'answer', ['sdp' => $this->sdp('10.40.5.6')]);

        $call = $this->reload($callId);

        $this->assertSame(CallPath::PATH_REMOTE, $call->media_path);
        $this->assertFalse($call->isWifiCall());
    }

    public function test_a_bogus_interface_report_is_refused_and_unknown_is_ignored(): void
    {
        $caller = $this->user();
        $callee = $this->user();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_A])
            ->postJson("/api/conversations/{$conversationId}/calls", ['network_type' => 'carrier'])
            ->assertStatus(422);

        $callId = $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_A])
            ->postJson("/api/conversations/{$conversationId}/calls", ['network_type' => 'unknown'])
            ->assertCreated()
            ->assertJsonPath('media_path', CallPath::PATH_UNKNOWN)
            ->assertJsonPath('path_source', null)
            ->assertJsonPath('is_wifi_call', false)
            ->json('id');

        $peers = $this->reload($callId)->path_probe['peers'];

        // `unknown` is a client saying nothing, which must not be filed under any radio.
        $this->assertSame([$caller->id], array_keys($peers));
        $this->assertArrayNotHasKey('iface', $peers[$caller->id]);
    }

    public function test_loopback_addresses_produce_no_claim(): void
    {
        $caller = $this->user();
        $callee = $this->user();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")->assertCreated()->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        // 127.0.0.1 is what every request in this file that forgets to set REMOTE_ADDR presents,
        // and two phones are never both on this server's loopback interface, so it proves nothing.
        $this->assertNull($this->reload($callId)->media_path);
        $this->assertNull($this->reload($callId)->path_probe);

        Sanctum::actingAs($caller);
        $this->getJson("/api/calls/{$callId}")
            ->assertOk()
            ->assertJsonPath('media_path', CallPath::PATH_UNKNOWN)
            ->assertJsonPath('path_source', null)
            ->assertJsonPath('is_wifi_call', false);
    }

    /**
     * @return array{0:int,1:User,2:User}
     */
    private function ring(User $caller, User $callee): array
    {
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_A])
            ->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        return [$callId, $caller, $callee];
    }

    private function fromIp(User $user, string $ip): self
    {
        Sanctum::actingAs($user);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signal(User $from, int $callId, string $ip, string $type, array $payload): void
    {
        $this->fromIp($from, $ip)
            ->postJson("/api/calls/{$callId}/signal", ['type' => $type, 'payload' => $payload])
            ->assertNoContent();
    }

    private function reload(int $callId): Call
    {
        return Call::query()->whereKey($callId)->firstOrFail();
    }

    /**
     * One `typ host` candidate, which is the only kind that names a local interface.
     */
    private function sdp(string $address): string
    {
        return implode("\r\n", [
            'v=0',
            'o=- 1 1 IN IP4 127.0.0.1',
            's=-',
            'm=audio 9 UDP/TLS/RTP/SAVPF 111',
            "a=candidate:1 1 udp 2122260223 {$address} 54321 typ host",
            'a=end-of-candidates',
        ]);
    }

    private function recordTokenIp(User $user, string $ip): void
    {
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => $user->getMorphClass(),
            'tokenable_id' => $user->id,
            'name' => 'call-path-test',
            'token' => hash('sha256', $user->id.'-'.$ip),
            'abilities' => '["*"]',
            'ip_address' => $ip,
            'last_used_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function conversationBetween(User $me, User $peer): int
    {
        Sanctum::actingAs($me);

        $response = $this->postJson('/api/conversations', ['user_id' => $peer->id])->assertSuccessful();

        return (int) ($response->json('data.id') ?? $response->json('id'));
    }

    private function groupConversation(User $owner, User ...$members): int
    {
        Sanctum::actingAs($owner);

        $response = $this->postJson('/api/conversations', [
            'type' => 'group',
            'title' => 'Path test group',
            'user_ids' => array_map(fn (User $member): int => $member->id, $members),
        ])->assertSuccessful();

        return (int) ($response->json('data.id') ?? $response->json('id'));
    }

    private function user(): User
    {
        return User::factory()->create();
    }
}
