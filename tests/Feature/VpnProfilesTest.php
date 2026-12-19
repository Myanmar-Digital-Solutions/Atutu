<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\MiniAppIconSet;
use App\Modules\MiniApps\Support\MiniAppPalette;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Users\Models\User;
use App\Modules\Vpn\Models\VpnServer;
use App\Modules\Vpn\Support\Manifests\VpnManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The VPN library, end to end: links in, passwords that stay out of every list response,
 * settings that survive a round trip, and one default per member.
 *
 * The assertions read values rather than status codes on purpose. Two failures are cheap to
 * ship and invisible in a 200: a list endpoint that quietly returns the real `ss://` link
 * instead of the masked one, and a save that stores the link but loses the parsed columns, so
 * the next screen shows an empty server. Both are caught here.
 */
class VpnProfilesTest extends TestCase
{
    use RefreshDatabase;

    private const SIP002 = 'ss://YWVzLTI1Ni1nY206c3VwZXJzZWNyZXRwYXNz@203.0.113.9:8388#Yangon';

    private const LEGACY = 'ss://YWVzLTI1Ni1nY206cGFzc3cwcmRAMTk4LjUxLjEwMC43OjgzODg=';

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create());
    }

    public function test_an_empty_library_still_answers_with_the_rules_a_client_needs(): void
    {
        $response = $this->getJson('/api/v1/vpn/servers')->assertOk();

        $this->assertSame([], $response->json('data'));
        $this->assertSame(24, $response->json('meta.limits.servers'));
        $this->assertContains('aes-256-gcm', $response->json('meta.ciphers'));
        $this->assertContains('192.168.0.0/16', $response->json('meta.local_cidrs'));
        $this->assertSame(['vpn', 'proxy'], array_column($response->json('meta.modes'), 'key'));
    }

    public function test_a_sip002_link_is_parsed_into_columns_and_never_echoes_its_password(): void
    {
        $response = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])
            ->assertCreated();

        $this->assertSame('Yangon', $response->json('data.remark'));
        $this->assertSame('203.0.113.9', $response->json('data.host'));
        $this->assertSame(8388, $response->json('data.port'));
        $this->assertSame('aes-256-gcm', $response->json('data.cipher'));
        $this->assertTrue($response->json('data.is_default'));
        $this->assertSame('vpn', $response->json('data.tunnel.mode'));
        $this->assertTrue($response->json('data.tunnel.bypass_local_networks'));
        $this->assertStringContainsString('••••', $response->json('data.masked_link'));
        $this->assertStringNotContainsString('supersecretpass', $response->getContent());

        $row = VpnServer::query()->sole();
        $this->assertNotSame(self::SIP002, $row->link_cipher);
        $this->assertStringStartsWith('enc:v1:', $row->link_cipher);
        $this->assertStringNotContainsString('supersecretpass', $row->link_cipher);
        $this->assertSame(15, (int) $row->password_length);
        $this->assertSame(self::SIP002, $row->link());
    }

    public function test_the_legacy_whole_endpoint_form_and_an_ipv6_host_are_both_accepted(): void
    {
        $this->postJson('/api/v1/vpn/servers', ['link' => self::LEGACY])
            ->assertCreated()
            ->assertJsonPath('data.host', '198.51.100.7')
            ->assertJsonPath('data.port', 8388)
            ->assertJsonPath('data.cipher', 'aes-256-gcm')
            ->assertJsonPath('data.remark', '198.51.100.7:8388');

        $this->postJson('/api/v1/vpn/servers', ['link' => 'ss://YWVzLTI1Ni1nY206bG9uZ2Vub3VnaHBhc3M@[2001:db8::42]:8388'])
            ->assertCreated()
            ->assertJsonPath('data.host', '2001:db8::42')
            ->assertJsonPath('data.ipv6', true)
            ->assertJsonPath('data.port', 8388);
    }

    public function test_a_transport_query_survives_and_shows_up_as_the_hops_shape(): void
    {
        $this->postJson('/api/v1/vpn/servers', [
            'link' => 'ss://YWVzLTI1Ni1nY206bG9uZ2Vub3VnaHBhc3M@edge.example.com:443?type=ws#Mandalay',
        ])->assertCreated()
            ->assertJsonPath('data.transport', 'ws')
            ->assertJsonPath('data.remark', 'Mandalay');
    }

    /**
     * A refusal has to name the thing the member pasted, because the alternative failure is a
     * tunnel that never comes up and a member who has no idea the link was the problem.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rejectedLinks(): array
    {
        return [
            'not a shadowsocks link' => [
                'vmess://U1VCMjAxOS1CRVcvMTY=',
                'Only ss:// (Shadowsocks) links are supported here.',
            ],
            'an unencrypted hop' => [
                'ss://bm9uZTpAMTk4LjUxLjEwMC43OjgzODg=',
                'unencrypted (method=none) hop',
            ],
            'a SIP003 plugin this build cannot run' => [
                'ss://YWVzLTI1Ni1nY206cGFzc3cwcmQ@198.51.100.7:8388?plugin=obfs-local%3Bobfs%3Dhttp',
                'SIP003 plugin',
            ],
            'no port' => [
                'ss://YWVzLTI1Ni1nY206cGFzc3cwcmQ@198.51.100.7',
                'no usable server port',
            ],
            'no cipher' => [
                'ss://cGFzc3cwcmQ@198.51.100.7:8388',
                'no cipher (method)',
            ],
            'garbage' => [
                'ss://not-base64-and-not-an-endpoint',
                'not a readable ss:// link',
            ],
        ];
    }

    public function test_unusable_links_are_refused_with_a_reason(): void
    {
        foreach (self::rejectedLinks() as $case => [$link, $reason]) {
            VpnServer::query()->delete();
            $response = $this->postJson('/api/v1/vpn/servers', ['link' => $link])
                ->assertUnprocessable($case);

            $this->assertNotEmpty($this->fieldMessages($response, 'link'), $case);
            $this->assertStringContainsString($reason, $this->fieldMessages($response, 'link')[0], $case);
            $this->assertSame(0, VpnServer::query()->count(), $case);
        }
    }

    public function test_the_plaintext_link_travels_through_one_endpoint_only(): void
    {
        $id = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])
            ->assertCreated()->json('data.id');

        $this->assertStringNotContainsString('supersecretpass', $this->getJson('/api/v1/vpn/servers')->getContent());
        $this->assertStringNotContainsString('supersecretpass', $this->getJson("/api/v1/vpn/servers/{$id}")->getContent());
        $this->assertStringNotContainsString('supersecretpass', $this->patchJson("/api/v1/vpn/servers/{$id}", ['remark' => 'Home'])->getContent());

        $this->getJson("/api/v1/vpn/servers/{$id}/link")
            ->assertOk()
            ->assertJsonPath('data.link', self::SIP002);
    }

    public function test_settings_are_rewritten_without_touching_the_stored_link(): void
    {
        $id = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->json('data.id');
        $before = VpnServer::query()->findOrFail($id)->link_cipher;

        $response = $this->patchJson("/api/v1/vpn/servers/{$id}", [
            'remark' => 'Office',
            'mode' => 'proxy',
            'dns_through_tunnel' => false,
            'blocked_apps' => ['com.facebook.katana', 'org.telegram.messenger'],
            'bypass_subnets' => ['192.168.0.0/16', '10.0.0.0/8'],
        ])->assertOk();

        $this->assertSame('Office', $response->json('data.remark'));
        $this->assertSame('proxy', $response->json('data.tunnel.mode'));
        $this->assertFalse($response->json('data.tunnel.dns_through_tunnel'));
        $this->assertSame(
            ['com.facebook.katana', 'org.telegram.messenger'],
            $response->json('data.tunnel.blocked_apps'),
        );
        $this->assertSame(['192.168.0.0/16', '10.0.0.0/8'], $response->json('data.tunnel.bypass_subnets'));
        $this->assertSame('203.0.113.9', $response->json('data.host'), 'renaming must not re-parse the world');
        $this->assertSame($before, VpnServer::query()->findOrFail($id)->link_cipher);
    }

    public function test_a_package_name_or_a_subnet_that_is_not_one_is_refused(): void
    {
        $id = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->json('data.id');

        $this->assertRefused($this->patchJson("/api/v1/vpn/servers/{$id}", ['blocked_apps' => ['not a package']]), 'blocked_apps');
        $this->assertRefused($this->patchJson("/api/v1/vpn/servers/{$id}", ['bypass_subnets' => ['192.168.0.0/33']]), 'bypass_subnets');
        $this->assertRefused($this->patchJson("/api/v1/vpn/servers/{$id}", ['mode' => 'tunnello']), 'mode');

        $this->assertSame('vpn', VpnServer::query()->findOrFail($id)->mode);
    }

    public function test_exactly_one_server_is_default_and_deleting_it_passes_the_flag_on(): void
    {
        $first = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->json('data.id');
        $second = $this->postJson('/api/v1/vpn/servers', ['link' => self::LEGACY])->json('data.id');

        $this->postJson("/api/v1/vpn/servers/{$second}/default")->assertOk();
        $this->assertFalse((bool) VpnServer::query()->findOrFail($first)->is_default);
        $this->assertTrue((bool) VpnServer::query()->findOrFail($second)->is_default);
        $this->assertSame(1, VpnServer::query()->where('is_default', true)->count());

        $this->deleteJson("/api/v1/vpn/servers/{$second}")->assertOk();
        $this->assertTrue((bool) VpnServer::query()->findOrFail($first)->is_default);
    }

    public function test_the_library_orders_itself_and_refuses_to_lose_a_server_doing_it(): void
    {
        $ids = [];

        foreach ([
            self::SIP002,
            self::LEGACY,
            'ss://YWVzLTEyOC1nY206bG9uZ2Vub3VnaHBhc3M@198.51.100.9:8388',
            'ss://YWVzLTEyOC1nY206bG9uZ2Vub3VnaHBhc3M@198.51.100.9:1234',
        ] as $link) {
            $ids[] = $this->postJson('/api/v1/vpn/servers', ['link' => $link])->json('data.id');
        }

        $this->assertSame($ids, VpnServer::query()->ordered()->pluck('id')->all());

        // A list that left a server out would silently move it to the bottom of the screen
        // the member is watching, so it is refused instead of applied.
        $this->assertRefused($this->postJson('/api/v1/vpn/order', ['order' => [$ids[2], $ids[0]]]), 'order');
        $this->assertRefused($this->postJson('/api/v1/vpn/order', ['order' => [...$ids, 9999]]), 'order');

        $this->postJson('/api/v1/vpn/order', ['order' => array_reverse($ids)])->assertOk();
        $this->assertSame(array_reverse($ids), VpnServer::query()->ordered()->pluck('id')->all());
    }

    public function test_a_connect_is_counted_without_recording_what_went_through_it(): void
    {
        $id = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->json('data.id');

        $this->postJson("/api/v1/vpn/servers/{$id}/connected")->assertOk()
            ->assertJsonPath('data.connect_count', 1);
        $this->postJson("/api/v1/vpn/servers/{$id}/connected")->assertOk()
            ->assertJsonPath('data.connect_count', 2);

        $row = VpnServer::query()->findOrFail($id);
        $this->assertSame(2, (int) $row->connect_count);
        $this->assertNotNull($row->last_connected_at);
        $this->assertNull($row->bypass_subnets, 'a connect must not rewrite what the member configured');
    }

    public function test_a_library_is_capped_so_one_member_cannot_fill_the_table(): void
    {
        config()->set('atutu.vpn.max_servers', 2);

        $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->assertCreated();
        $this->postJson('/api/v1/vpn/servers', ['link' => self::LEGACY])->assertCreated();

        $this->assertRefused($this->postJson('/api/v1/vpn/servers', [
            'link' => 'ss://YWVzLTEyOC1nY206bG9uZ2Vub3VnaHBhc3M@198.51.100.9:8388',
        ]));
    }

    public function test_a_preview_assesses_a_link_without_writing_anything(): void
    {
        $response = $this->postJson('/api/v1/vpn/preview', [
            'link' => 'ss://cmM0LW1kNTpqaW0@198.51.100.7:8388#Old',
        ])->assertOk();

        $this->assertSame('rc4-md5', $response->json('data.cipher'));
        $this->assertStringNotContainsString('jim', $response->getContent());
        $this->assertSame('error', $response->json('data.diagnostics.0.level'));
        $this->assertSame(0, VpnServer::query()->count());
    }

    public function test_a_stored_server_carries_the_notes_a_member_act_on(): void
    {
        $plain = $this->postJson('/api/v1/vpn/servers', [
            'link' => 'ss://YWVzLTI1Ni1nY206bG9uZ2Vub3VnaHBhc3M@203.0.113.9:8388',
        ])->assertCreated();

        $this->assertSame(['info'], array_column($plain->json('data.diagnostics'), 'level'));
        $this->assertStringContainsString('Plain TCP', $plain->json('data.diagnostics.0.message'));

        $short = $this->postJson('/api/v1/vpn/servers', [
            'link' => 'ss://YWVzLTI1Ni1nY206YWJj@203.0.113.10:8388',
        ])->assertCreated();

        $this->assertSame(['info', 'warn'], array_column($short->json('data.diagnostics'), 'level'));
        $this->assertStringContainsString('3 characters', $short->json('data.diagnostics.1.message'));

        $wrapped = $this->postJson('/api/v1/vpn/servers', [
            'link' => 'ss://YWVzLTI1Ni1nY206c2VjcmV0cGFzc3dvcmQ@203.0.113.11:8388?type=ws',
        ])->assertCreated();

        $this->assertSame(['ok'], array_column($wrapped->json('data.diagnostics'), 'level'));

        $legacy = $this->postJson('/api/v1/vpn/servers', [
            'link' => 'ss://cmM0LW1kNTpqaW0tZm9yLWV2ZXI@198.51.100.7:8388',
        ])->assertCreated();

        $this->assertSame(['error', 'info'], array_column($legacy->json('data.diagnostics'), 'level'));
    }

    public function test_another_members_server_does_not_exist_as_far_as_the_api_is_concerned(): void
    {
        $id = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->json('data.id');
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/vpn/servers/{$id}")->assertNotFound();
        $this->getJson("/api/v1/vpn/servers/{$id}/link")->assertNotFound();
        $this->patchJson("/api/v1/vpn/servers/{$id}", ['remark' => 'Mine now'])->assertNotFound();
        $this->deleteJson("/api/v1/vpn/servers/{$id}")->assertNotFound();
        $this->postJson("/api/v1/vpn/servers/{$id}/default")->assertNotFound();
        $this->getJson('/api/v1/vpn/servers')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_module_is_a_launcher_tile_the_kernel_can_explain(): void
    {
        $manifest = app(ManifestRegistry::class)->find('vpn');

        $this->assertInstanceOf(VpnManifest::class, $manifest);
        $this->assertSame('VPN', $manifest->name());
        $this->assertSame(BundleTier::NATIVE, $manifest->delivery());
        $this->assertTrue($manifest->isLauncherTile());
        $this->assertSame('#0B6BCB', $manifest->color());
        $this->assertSame('#0B6BCB', MiniAppPalette::color('vpn'));
        $this->assertArrayHasKey($manifest->icon(), MiniAppIconSet::all());
        $this->assertSame(['home', 'server', 'add'], array_keys($manifest->links()));
        $this->assertSame(['cloud-storage', 'doc-scanner', 'wallet'], $manifest->relatedApps());
        $this->assertSame([], array_diff($manifest->entities(), ['vpn.server']));

        $user = $this->user();
        $this->assertSame('No server yet', $manifest->statusFor($user)['label']);

        $this->actingAs($user);
        $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->assertCreated();
        $status = $manifest->statusFor($user->fresh());

        $this->assertSame('positive', $status['tone']);
        $this->assertSame('Ready · Yangon', $status['label']);
        $this->assertSame(1, $status['badge']);
    }

    public function test_replacing_a_link_reparses_every_column_and_refuses_a_bad_one_without_touching_the_row(): void
    {
        $id = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->json('data.id');
        $before = VpnServer::query()->findOrFail($id);

        $this->assertRefused($this->patchJson("/api/v1/vpn/servers/{$id}", [
            'link' => 'vmess://not-allowed',
        ]), 'link');

        $afterRefusal = VpnServer::query()->findOrFail($id);
        $this->assertSame($before->link_cipher, $afterRefusal->link_cipher);
        $this->assertSame('203.0.113.9', $afterRefusal->host);
        $this->assertSame('Yangon', $afterRefusal->remark);

        $rotated = 'ss://YWVzLTI1Ni1nY206bmV3c2VjcmV0cGFzc3dvcmQ@198.51.100.20:443#Mandalay';
        $updated = $this->patchJson("/api/v1/vpn/servers/{$id}", ['link' => $rotated])
            ->assertOk()
            ->assertJsonPath('data.host', '198.51.100.20')
            ->assertJsonPath('data.port', 443)
            ->assertJsonPath('data.remark', 'Mandalay');

        $this->assertStringNotContainsString('newsecretpassword', $updated->getContent());
        $this->getJson("/api/v1/vpn/servers/{$id}/link")
            ->assertOk()
            ->assertJsonPath('data.link', $rotated);

        $row = VpnServer::query()->findOrFail($id);
        $this->assertStringStartsWith('enc:v1:', $row->link_cipher);
        $this->assertSame(17, (int) $row->password_length);
    }

    private function user(): User
    {
        return auth()->user() ?? User::query()->sole();
    }

    /**
     * @param  list<string>  $fields
     */
    private function assertRefused(TestResponse $response, string ...$fields): void
    {
        $response->assertUnprocessable();

        foreach ($fields as $field) {
            $this->assertNotSame([], $this->fieldMessages($response, $field), 'the screen keys its message off this field');
        }
    }

    /**
     * The operator's side of the vertical: one settings page holds the kill cord and the three
     * ceilings, and what it stores is what the API both states in `meta` and enforces on save.
     * A ceiling that the list advertises but the writer ignores is the kind of bug a client
     * only finds by filling a library past what the server meant to allow.
     */
    public function test_an_operator_sets_the_limits_the_library_then_answers_with(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.vpn.settings'))
            ->assertOk()
            ->assertSee('Servers per member');

        $this->actingAs($admin)
            ->put(route('admin.vpn.settings.update'), [
                'settings' => [
                    'enabled' => '1',
                    'max_servers' => '2',
                    'max_bypass_apps' => '8',
                    'max_bypass_subnets' => '4',
                ],
            ])
            ->assertRedirect(route('admin.vpn.settings'))
            ->assertSessionHasNoErrors();

        app(SettingsConfigurator::class)->apply();

        $this->assertSame(2, config('atutu.vpn.max_servers'));
        $this->assertSame(8, config('atutu.vpn.max_bypass_apps'));

        $this->getJson('/api/v1/vpn/servers')->assertOk()
            ->assertJsonPath('meta.limits.servers', 2)
            ->assertJsonPath('meta.limits.bypass_subnets', 4);

        $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->assertCreated();
        $this->postJson('/api/v1/vpn/servers', ['link' => self::LEGACY])->assertCreated();

        $third = $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002]);
        $this->assertSame(422, $third->status());
        $this->assertStringContainsString('2 servers', implode(' ', $this->fieldMessages($third, 'link')));
    }

    /**
     * Off means 404, not a locked screen: an installation that has not switched VPN on should not
     * confirm to a curious member that the feature exists somewhere. The rows survive either way,
     * which is the whole promise of a bring-your-own-server library.
     */
    public function test_switching_the_module_off_hides_the_library_and_switching_it_back_returns_it(): void
    {
        $this->postJson('/api/v1/vpn/servers', ['link' => self::SIP002])->assertCreated();

        config(['atutu.vpn.enabled' => false]);

        $this->getJson('/api/v1/vpn/servers')->assertNotFound();
        $this->postJson('/api/v1/vpn/servers', ['link' => self::LEGACY])->assertNotFound();

        config(['atutu.vpn.enabled' => true]);

        $this->getJson('/api/v1/vpn/servers')->assertOk()
            ->assertJsonPath('data.0.remark', 'Yangon');
        $this->assertSame(1, VpnServer::query()->count());
    }

    /**
     * A thrown ValidationException lands its messages under `error.details.<field>` and a
     * request that returns its own 422 under `error.details.fields.<field>`, so the wording is
     * read through whichever shape the envelope used.
     *
     * @return list<string>
     */
    private function fieldMessages(TestResponse $response, string $field): array
    {
        $details = (array) $response->json('error.details');
        $carries = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;
        $messages = $carries[$field] ?? [];

        return array_values(array_map(
            static fn (mixed $message): string => (string) $message,
            is_array($messages) ? $messages : [$messages],
        ));
    }
}
