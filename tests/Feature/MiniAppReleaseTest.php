<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\MiniAppInstall;
use App\Modules\MiniApps\Models\MiniAppRelease;
use App\Modules\MiniApps\Support\Bundle\BundleSigner;
use App\Modules\MiniApps\Support\Bundle\ReleasePublisher;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The delivery spine exactly as a phone meets it.
 *
 * The Flutter kernel refuses a bundle whose signature does not open with the key pinned in
 * the binary, so a server that stops signing — or that offers a release nobody decided to
 * ship — is not a dashboard glitch: every downloadable mini app becomes an error page at
 * once. These tests therefore assert the fields the kernel reads, and the refusals it
 * depends on, rather than the ones an admin screen happens to show.
 */
class MiniAppReleaseTest extends TestCase
{
    use RefreshDatabase;

    private array $keys;

    private string $workspace;

    /** The private bundle disk, pointed at a folder this run deletes. */
    private string $artifactRoot;

    protected function setUp(): void
    {
        parent::setUp();

        // Not `Storage::fake()`: the fake loses the disk's `serve` flag, and that flag is
        // what makes a local bundle link signed rather than merely long. The disk has to be
        // dropped from the manager's cache because the service provider already resolved it
        // at boot, and a fake would never have asked for the real one.
        $this->artifactRoot = storage_path('framework/testing/miniapps-'.Str::random(10));

        config([
            'filesystems.disks.miniapps.root' => $this->artifactRoot,
            'filesystems.disks.miniapps.url' => 'http://bundles.test/mini-app-bundles',
        ]);

        app('filesystem')->forgetDisk('miniapps');

        // A throwaway pair per run: signing is the behaviour under test, so the
        // deployment's real seed is neither needed nor written anywhere here.
        $this->keys = BundleSigner::generate();

        config([
            'atutu.platform.release_signing_seed' => $this->keys['seed'],
            'atutu.platform.release_verify_keys' => ['test' => $this->keys['public_key']],
        ]);

        $this->workspace = storage_path('framework/testing/mini-apps-'.Str::random(10));
        File::ensureDirectoryExists($this->workspace);

        // The app puts its build number on every request, and a bundle that declares a host
        // floor is only offered to a host that says it clears it — without one these
        // requests would prove the catalog's silence rather than its answers.
        $this->withHeaders(['X-Host-Version' => '1.0.0']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->workspace);
        File::deleteDirectory($this->artifactRoot);

        parent::tearDown();
    }

    public function test_a_published_web_bundle_is_offered_with_the_bytes_the_kernel_verifies(): void
    {
        $this->publish(resource_path('mini-apps/weather'), ['status' => 'published']);
        $this->actingAsMember();

        $response = $this->getJson('/api/v1/mini-apps/releases')
            ->assertOk()
            ->assertJsonPath('meta.channel', 'stable')
            ->assertJsonPath('data.0.slug', 'weather')
            ->assertJsonPath('data.0.tier', 'web')
            ->assertJsonPath('data.0.entry', 'index.html')
            ->assertJsonPath('data.0.state', 'missing')
            ->assertJsonPath('data.0.key_id', $this->keys['key_id'])
            ->assertJsonPath('data.0.name', 'Natural Disasters & Alerts');

        $row = $response->json('data.0');

        // These three are what the phone hashes, opens and unpacks; a release missing any
        // of them installs on no device.
        $this->assertSame(64, strlen((string) $row['sha256']));
        $this->assertNotSame('', (string) $row['signature']);
        $this->assertGreaterThan(0, (int) $row['bytes']);
        $this->assertContains('notifications.send', $row['capabilities']);
        $this->assertSame('home', array_column($row['links'], 'key')[0]);

        $release = MiniAppRelease::query()->sole();
        $this->assertTrue(Storage::disk('miniapps')->exists($release->artifact_path));
    }

    public function test_the_phone_is_told_what_it_already_holds_so_one_request_checks_updates(): void
    {
        $this->publish(resource_path('mini-apps/weather'), ['status' => 'published']);
        $this->actingAsMember();

        $this->getJson('/api/v1/mini-apps/releases?installed=weather:1.0.0')
            ->assertOk()
            ->assertJsonPath('data.0.state', 'installed')
            ->assertJsonPath('data.0.installed_version', '1.0.0');

        // An older bundle on the phone is the only case a tile should offer an update.
        $this->getJson('/api/v1/mini-apps/releases?installed=weather:0.9.0')
            ->assertOk()
            ->assertJsonPath('data.0.state', 'update');
    }

    public function test_an_artifact_that_stops_matching_its_record_is_caught_before_a_member_notices(): void
    {
        $publisher = app(ReleasePublisher::class);
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];

        $this->assertTrue($publisher->audit($release)['ok']);

        // A truncated upload or a rewritten file changes the bytes but no row, which is
        // why the audit re-reads the artifact instead of trusting the catalog.
        Storage::disk('miniapps')->put(
            $release->artifact_path,
            Storage::disk('miniapps')->get($release->artifact_path).'tampered',
        );

        $audit = $publisher->audit($release->fresh());

        $this->assertFalse($audit['ok']);
        $this->assertNotEmpty($audit['problems']);
    }

    public function test_a_bundle_reaching_for_a_capability_the_app_never_declared_is_never_packed(): void
    {
        $dir = $this->bundle('weather', [
            'slug' => 'weather',
            'version' => '1.1.0',
            'tier' => 'web',
            'entry' => 'index.html',
            'name' => ['en' => 'Weather'],
            'capabilities' => ['wallet.charge'],
        ], [
            'index.html' => '<!doctype html><html><body><div id="x"></div><script src="app.js"></script></body></html>',
            'app.js' => 'Atutu.request("GET","weather");',
        ]);

        $result = app(ReleasePublisher::class)->fromDirectory('weather', $dir, ['status' => 'published']);

        $this->assertNotEmpty($result['problems']);
        $this->assertStringContainsString('wallet.charge', implode(' ', $result['problems']));
        $this->assertSame(0, MiniAppRelease::query()->count());
        $this->assertSame([], Storage::disk('miniapps')->allFiles());
    }

    public function test_a_draft_is_not_offered_and_a_retired_release_stops_being_offered(): void
    {
        $release = $this->publish($this->webBundle('1.0.0'))['release'];
        $this->actingAsMember();

        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(0, 'data');

        $release->update(['status' => MiniAppRelease::STATUS_PUBLISHED, 'published_at' => now()]);
        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(1, 'data');

        // Pulling a rollout must strand nothing: the phone keeps the bundle it holds and
        // simply stops being offered the file.
        $release->update(['status' => MiniAppRelease::STATUS_RETIRED]);
        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/mini-apps/weather/ui')->assertNotFound();
    }

    public function test_a_member_outside_a_rollout_is_not_shown_a_bundle_the_operator_can_still_open(): void
    {
        $this->publish($this->webBundle('1.0.0'), [
            'status' => 'published',
            'rollout' => 0,
        ]);

        $this->actingAsMember();
        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(0, 'data');

        // A staged release nobody can see would be untestable, so staff always fall inside
        // whatever percentage is being shipped.
        $this->actingAs($this->admin());
        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_host_too_old_to_run_a_bundle_is_not_offered_it(): void
    {
        $this->publish($this->webBundle('1.0.0'), ['status' => 'published'])['release']
            ->update(['min_host_version' => '9.9.9']);

        $this->actingAsMember();

        // The header is what the app sends; the query parameter lets a person answer the
        // same question from a browser.
        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/mini-apps/releases?host=9.9.10')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_another_channel_is_not_reachable_by_guessing_a_query_parameter(): void
    {
        $this->publish($this->webBundle('2.0.0'), [
            'channel' => MiniAppRelease::CHANNEL_BETA,
            'status' => 'published',
        ]);

        $this->actingAsMember();
        $this->getJson('/api/v1/mini-apps/releases?channel=beta')
            ->assertOk()
            ->assertJsonPath('meta.channel', MiniAppRelease::CHANNEL_STABLE)
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->admin());
        $this->getJson('/api/v1/mini-apps/releases?channel=beta')
            ->assertOk()
            ->assertJsonPath('meta.channel', MiniAppRelease::CHANNEL_BETA)
            ->assertJsonCount(1, 'data');
    }

    public function test_the_download_link_is_signed_and_short_lived_never_a_stable_path(): void
    {
        $this->publish(resource_path('mini-apps/weather'), ['status' => 'published']);
        $this->actingAsMember();

        $response = $this->postJson('/api/v1/mini-apps/weather/release/download')->assertOk();

        $url = $response->json('data.download_url');

        // Both halves matter: an expiry, so a leaked link dies, and a signature, so a
        // rewritten path stops being someone else's bundle.
        $this->assertMatchesRegularExpression('/[?&]expires=\d+/', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('/weather/stable/', $url);
        $this->assertGreaterThan(time(), strtotime((string) $response->json('data.expires_at')));
        $this->assertSame($this->keys['key_id'], $response->json('data.key_id'));

        // An unpublished slug has no link to hand out, and the answer must not say why in
        // a way that maps the shelf.
        $this->postJson('/api/v1/mini-apps/not-an-app/release/download')->assertNotFound();
    }

    public function test_a_web_bundle_refuses_to_be_served_as_a_page_spec(): void
    {
        $this->publish(resource_path('mini-apps/weather'), ['status' => 'published']);
        $this->actingAsMember();

        // A web bundle's files reference each other, so one JSON member would be a broken
        // screen rather than a smaller download.
        $this->getJson('/api/v1/mini-apps/weather/ui')->assertStatus(409);
    }

    public function test_a_page_spec_only_answers_for_links_the_manifest_published(): void
    {
        $this->publish(resource_path('mini-apps/dictionary'), ['status' => 'published']);
        $this->actingAsMember();

        $home = $this->getJson('/api/v1/mini-apps/dictionary/ui')->assertOk();

        $this->assertSame('pages/home.json', $home->json('data.entry'));
        $this->assertSame('Myanmar Dictionary', $home->json('data.spec.title.en'));
        $this->assertIsArray($home->json('data.spec.sections'));
        $this->assertSame(64, strlen((string) $home->json('meta.sha256')));

        // The entry page is a different file, reached by the link key the manifest names,
        // and it declares the param a deep link has to carry.
        $entry = $this->getJson('/api/v1/mini-apps/dictionary/ui?link=entry')->assertOk();
        $this->assertSame('pages/entry.json', $entry->json('data.entry'));
        $this->assertNotSame($home->json('data.spec'), $entry->json('data.spec'));
        $this->assertArrayHasKey('id', $entry->json('data.spec.params'));

        // An unknown link is a 404, and a path is never taken from the caller: this endpoint
        // would otherwise read any member of the archive.
        $this->getJson('/api/v1/mini-apps/dictionary/ui?link=bogus')->assertNotFound();
        $this->getJson('/api/v1/mini-apps/dictionary/ui?link=../atutu')->assertNotFound();
    }

    public function test_an_install_report_lands_on_the_one_row_per_member_and_app(): void
    {
        $user = $this->actingAsMember();
        $this->publish(resource_path('mini-apps/weather'), ['status' => 'published']);

        $this->postJson('/api/v1/mini-apps/weather/installs', [
            'version' => '1.0.0',
            'status' => MiniAppInstall::STATUS_INSTALLED,
            'platform' => 'android',
            'host' => '1.0.0',
            'bytes' => 5240,
            'duration_ms' => 410,
        ])->assertCreated()->assertJsonPath('data.status', 'installed');

        // A phone that updates reports again: the row is what an operator counts, so a
        // second report has to move it rather than duplicate it.
        $this->postJson('/api/v1/mini-apps/weather/installs', [
            'version' => '1.0.1',
            'status' => MiniAppInstall::STATUS_UPDATED,
        ])->assertCreated();

        $this->assertSame(1, MiniAppInstall::query()->where('user_id', $user->id)->count());
        $this->assertSame('1.0.1', MiniAppInstall::query()->sole()->version);

        $this->postJson('/api/v1/mini-apps/weather/installs', ['version' => '1.0.1', 'status' => 'maybe'])
            ->assertStatus(422);
    }

    public function test_the_catalog_is_a_members_own_and_not_anyones_to_read(): void
    {
        $this->publish(resource_path('mini-apps/weather'), ['status' => 'published']);

        $this->getJson('/api/v1/mini-apps/releases')->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, string>  $files
     */
    private function bundle(string $slug, array $manifest, array $files = []): string
    {
        $dir = $this->workspace.'/'.$slug;
        File::ensureDirectoryExists($dir);
        File::put($dir.'/atutu.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        foreach ($files as $path => $contents) {
            File::ensureDirectoryExists(dirname($dir.'/'.$path));
            File::put($dir.'/'.$path, $contents);
        }

        return $dir;
    }

    /**
     * A web bundle on disk, as a developer would leave it: a page, the script it names,
     * and the manifest at the root.
     */
    private function webBundle(string $version): string
    {
        return $this->bundle('weather', $this->webManifest($version), [
            'index.html' => '<!doctype html><html><head><title>Weather</title></head>'
                .'<body><div id="alerts"></div><script src="app.js"></script></body></html>',
            'app.js' => 'Atutu.request("GET", "weather").then(function () {});',
            'style.css' => '#alerts{color:#0284c7}',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function webManifest(string $version): array
    {
        return [
            'slug' => 'weather',
            'version' => $version,
            'tier' => 'web',
            'entry' => 'index.html',
            'name' => ['en' => 'Weather', 'my' => 'ရာသီဥတု'],
            'capabilities' => [],
            'links' => [['key' => 'home', 'screen' => 'home']],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{release: MiniAppRelease, problems: list<string>, files: list<array{path: string, bytes: int}>, manifest: mixed, bytes: int, tier: string, channel: string, rollout: int, status: string, min_host_version: ?string, warnings: list<string>}
     */
    private function publish(string $directory, array $options = []): array
    {
        return app(ReleasePublisher::class)
            ->fromDirectory(basename($directory), $directory, $options);
    }

    private function actingAsMember(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }
}
