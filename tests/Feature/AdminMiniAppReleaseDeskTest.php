<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\MiniAppInstall;
use App\Modules\MiniApps\Models\MiniAppRelease;
use App\Modules\MiniApps\Support\Bundle\BundleSigner;
use App\Modules\MiniApps\Support\Bundle\ReleasePublisher;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The release desk, judged by the one question it exists to answer.
 *
 * A mini app that ships broken does not look broken from the admin side: the row is
 * green, the file is on the shelf, and every phone that downloads it refuses the bytes.
 * So these tests check that the desk reports what the kernel reads and refuses the
 * transitions the kernel would not survive — not that the page happens to render.
 */
class AdminMiniAppReleaseDeskTest extends TestCase
{
    use RefreshDatabase;

    private array $keys;

    private string $workspace;

    private string $artifactRoot;

    protected function setUp(): void
    {
        parent::setUp();

        // Same discipline as the client-side release tests: a real disk rooted in a
        // folder this run deletes. `Storage::fake()` drops the `serve` flag that makes a
        // bundle link signed, and the desk reads artifacts off the disk to answer at all.
        $this->artifactRoot = storage_path('framework/testing/miniapps-'.Str::random(10));

        config([
            'filesystems.disks.miniapps.root' => $this->artifactRoot,
            'filesystems.disks.miniapps.url' => 'http://bundles.test/mini-app-bundles',
        ]);

        app('filesystem')->forgetDisk('miniapps');

        $this->keys = BundleSigner::generate();

        config([
            'atutu.platform.release_signing_seed' => $this->keys['seed'],
            'atutu.platform.release_verify_keys' => ['test' => $this->keys['public_key']],
        ]);

        $this->workspace = storage_path('framework/testing/mini-apps-'.Str::random(10));
        File::ensureDirectoryExists($this->workspace);

        // The desk previews the shelf for the build number the app reports, and the
        // client endpoints gate a release with a host floor on the same header.
        $this->withHeaders(['X-Host-Version' => '1.0.0']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->workspace);
        File::deleteDirectory($this->artifactRoot);

        parent::tearDown();
    }

    public function test_the_desk_lists_what_the_kernel_reads(): void
    {
        $this->publish(resource_path('mini-apps/weather'), ['status' => 'published', 'rollout' => 40]);
        $this->actingAsAdmin();

        foreach ([MiniAppInstall::STATUS_INSTALLED, MiniAppInstall::STATUS_FAILED] as $status) {
            MiniAppInstall::query()->create([
                'user_id' => User::factory()->create()->id,
                'slug' => 'weather',
                'version' => '1.0.0',
                'channel' => 'stable',
                'tier' => 'web',
                'status' => $status,
            ]);
        }

        $this->get('/admin/mini-apps/releases')
            ->assertOk()
            // Every one of these is a field the Flutter kernel reads before it unpacks.
            ->assertSee('weather')
            ->assertSee('1.0.0')
            ->assertSee('index.html')
            ->assertSee($this->keys['key_id'].' pinned')
            ->assertSee('Artifact ok')
            ->assertSee('Live 40%')
            // Staff sit inside a staged rollout by design, so an operator sees the very
            // release their own app would be handed.
            ->assertSee('Offered to you')
            ->assertSee('1 failed');
    }

    public function test_a_release_signed_with_an_unpinned_key_is_flagged(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];
        $release->forceFill(['signing_key_id' => 'deadbeef0000'])->save();

        $this->actingAsAdmin();

        $this->get('/admin/mini-apps/releases')
            ->assertOk()
            ->assertSee('deadbeef0000 not pinned');
    }

    public function test_a_missing_artifact_is_reported_instead_of_failing_quietly(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];

        Storage::disk('miniapps')->delete($release->artifact_path);

        $this->actingAsAdmin();

        $this->get('/admin/mini-apps/releases')
            ->assertOk()
            ->assertSee('Artifact missing');
    }

    public function test_a_compiled_release_is_listed_without_pretending_to_have_bytes(): void
    {
        MiniAppRelease::query()->create([
            'slug' => 'grabit',
            'version' => '1.0.0',
            'tier' => 'native',
            'channel' => 'stable',
            'status' => MiniAppRelease::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $this->actingAsAdmin();

        // A `native` row is a record of what the binary already carries. Showing it a
        // missing artifact would be a false alarm, and showing it a size a lie.
        $this->get('/admin/mini-apps/releases')
            ->assertOk()
            ->assertSee('grabit')
            ->assertSee('Nothing to download')
            ->assertSee('in the binary');
    }

    public function test_ship_only_publishes_a_bundle_that_still_verifies(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'draft'])['release'];
        $admin = $this->actingAsAdmin();

        $this->patch('/admin/mini-apps/releases/'.$release->id.'/publish')
            ->assertRedirect()
            ->assertSessionHas('status');

        $release->refresh();

        $this->assertSame(MiniAppRelease::STATUS_PUBLISHED, $release->status);
        $this->assertSame($admin->id, $release->published_by);
        $this->assertNotNull($release->published_at);
        $this->assertTrue(AuditLog::query()->where('action', 'admin.mini_app_release_published')->exists());
    }

    public function test_ship_refuses_a_bundle_whose_bytes_no_longer_match(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'draft'])['release'];

        Storage::disk('miniapps')->put(
            $release->artifact_path,
            Storage::disk('miniapps')->get($release->artifact_path).'tampered',
        );

        $this->actingAsAdmin();

        $this->patch('/admin/mini-apps/releases/'.$release->id.'/publish')
            ->assertSessionHasErrors('release');

        $this->assertSame(MiniAppRelease::STATUS_DRAFT, $release->fresh()->status);
        $this->assertNull($release->fresh()->published_at);
    }

    public function test_pull_stops_offering_a_release_without_deleting_the_bytes(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];
        $member = $this->member();

        Sanctum::actingAs($member);
        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(1, 'data');

        $this->actingAsAdmin();
        $this->patch('/admin/mini-apps/releases/'.$release->id.'/retire')
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame(MiniAppRelease::STATUS_RETIRED, $release->fresh()->status);
        $this->assertTrue(Storage::disk('miniapps')->exists($release->artifact_path));

        // A member who already installed it keeps the bundle; the shelf simply closes.
        Sanctum::actingAs($member->fresh());
        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_rollout_lever_moves_without_repacking_anything(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];
        $this->actingAsAdmin();

        $this->patch('/admin/mini-apps/releases/'.$release->id.'/rollout', ['percent' => 15])
            ->assertSessionHas('status');

        $release->refresh();

        $this->assertSame(15, $release->rollout_percent);
        $this->assertSame(MiniAppRelease::STATUS_PUBLISHED, $release->status);

        // A percentage outside the bucket space would ship to nobody, or to everybody.
        $this->patch('/admin/mini-apps/releases/'.$release->id.'/rollout', ['percent' => 150])
            ->assertSessionHasErrors('percent');
        $this->assertSame(15, $release->fresh()->rollout_percent);
    }

    public function test_moving_a_release_between_channels_keeps_its_download_working(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];
        $admin = $this->admin();

        $this->actingAs($admin, 'web');
        $this->patch('/admin/mini-apps/releases/'.$release->id.'/channel', ['channel' => 'beta'])
            ->assertSessionHas('status');

        $this->assertSame('beta', $release->fresh()->channel);

        // The link is signed from the stored path, so changing an audience never means
        // moving the file, and a phone mid-download keeps working.
        Sanctum::actingAs($admin->fresh());
        $this->postJson('/api/v1/mini-apps/weather/release/download?channel=beta')
            ->assertOk()
            ->assertJsonPath('data.key_id', $this->keys['key_id'])
            ->assertJsonPath('data.channel', 'beta');

        // And it really was an audience switch: stable members are no longer offered it.
        Sanctum::actingAs($this->member());
        $this->getJson('/api/v1/mini-apps/releases')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_verify_proves_the_bytes_a_phone_would_download(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];
        $this->actingAsAdmin();

        $this->post('/admin/mini-apps/releases/'.$release->id.'/verify')
            ->assertSessionHas('status', fn (string $message): bool => str_contains($message, 'verified'));

        $this->assertTrue(AuditLog::query()->where('action', 'admin.mini_app_release_audited')->exists());
    }

    public function test_verify_catches_an_artifact_rewritten_after_it_shipped(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];

        Storage::disk('miniapps')->put($release->artifact_path, 'not-a-zip-anymore');

        $this->actingAsAdmin();

        // One request per scenario: an identical retry inside the dedupe window is
        // collapsed by design, and this desk must not depend on being clicked twice.
        $this->post('/admin/mini-apps/releases/'.$release->id.'/verify')
            ->assertSessionHasErrors('release');
    }

    public function test_the_desk_is_not_reachable_by_members(): void
    {
        $release = $this->publish(resource_path('mini-apps/weather'), ['status' => 'published'])['release'];

        $this->get('/admin/mini-apps/releases')->assertRedirect(route('admin.login'));

        $this->actingAs($this->member(), 'web');
        $this->get('/admin/mini-apps/releases')->assertForbidden();
        $this->patch('/admin/mini-apps/releases/'.$release->id.'/retire')->assertForbidden();
        $this->patch('/admin/mini-apps/releases/'.$release->id.'/rollout', ['percent' => 0])->assertForbidden();
        $this->post('/admin/mini-apps/releases/'.$release->id.'/verify')->assertForbidden();
    }

    public function test_an_app_that_never_shipped_is_listed_as_awaiting_a_bundle(): void
    {
        $this->publish(resource_path('mini-apps/weather'), ['status' => 'published']);
        $this->actingAsAdmin();

        // The dictionary declares `sdui`, so its tile promises a download that has never
        // been packed. Nothing else in the console says which apps are in that state.
        $this->get('/admin/mini-apps/releases')
            ->assertOk()
            ->assertSee('Downloadable, never packed')
            ->assertSee('dictionary');

        MiniAppRelease::query()->delete();

        $this->get('/admin/mini-apps/releases')
            ->assertOk()
            ->assertSee('No releases match this filter');
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function publish(string $directory, array $options = []): array
    {
        return app(ReleasePublisher::class)
            ->fromDirectory(basename($directory), $directory, $options);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function member(): User
    {
        return User::factory()->create();
    }

    private function actingAsAdmin(): User
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'web');

        return $admin;
    }
}
