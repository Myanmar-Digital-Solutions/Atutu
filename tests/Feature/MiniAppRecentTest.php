<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Models\MiniAppLaunch;
use App\Modules\Users\Models\User;
use Database\Seeders\MiniAppsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MiniAppRecentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The seeder is the authority on which tiles exist and it gains rows as mini
     * apps land, so these tests read real slugs instead of naming them.
     *
     * @return list<string>
     */
    private function slugs(int $count = 3): array
    {
        return MiniApp::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->limit($count)
            ->pluck('slug')
            ->all();
    }

    public function test_recent_requires_authentication(): void
    {
        $this->getJson('/api/v1/mini-apps/recent')->assertUnauthorized();
    }

    public function test_a_launch_requires_authentication(): void
    {
        $this->postJson('/api/v1/mini-apps/shop/launch')->assertUnauthorized();
    }

    public function test_a_new_member_has_no_history(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/mini-apps/recent')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_a_launch_comes_back_as_a_launcher_tile(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        [$first] = $this->slugs(1);

        $this->postJson("/api/v1/mini-apps/{$first}/launch")->assertOk();

        $response = $this->getJson('/api/v1/mini-apps/recent')->assertOk();

        $data = $response->json('data');

        $this->assertCount(1, $data);
        $this->assertSame($first, $data[0]['slug']);
        // The client renders these exactly like /mini-apps, so the shapes must agree.
        $this->assertArrayHasKey('gradient', $data[0]);
        $this->assertArrayHasKey('icon', $data[0]);
    }

    public function test_the_tiles_come_back_in_the_order_they_were_opened(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        [$oldest, $middle, $newest] = $this->slugs(3);

        // Launches are stamped to the second, so they are spaced out rather than
        // collapsed into one instant the store cannot tell apart.
        foreach ([$oldest, $middle, $newest] as $slug) {
            $this->travel(2)->seconds();

            $this->postJson("/api/v1/mini-apps/{$slug}/launch")->assertOk();
        }

        $this->assertSame(
            [$newest, $middle, $oldest],
            array_column($this->getJson('/api/v1/mini-apps/recent')->json('data'), 'slug'),
        );

        $this->travelBack();
    }

    public function test_reopening_an_app_moves_it_rather_than_stacking_a_row(): void
    {
        $this->seed(MiniAppsSeeder::class);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        [$first, $second] = $this->slugs(2);

        $this->postJson("/api/v1/mini-apps/{$first}/launch")->assertOk();

        $this->travel(2)->seconds();

        $this->postJson("/api/v1/mini-apps/{$second}/launch")->assertOk();

        $this->travel(2)->seconds();

        $this->postJson("/api/v1/mini-apps/{$first}/launch")->assertOk();

        $this->assertSame(2, MiniAppLaunch::query()->where('user_id', $user->id)->count());

        $this->assertSame(
            [$first, $second],
            array_column($this->getJson('/api/v1/mini-apps/recent')->json('data'), 'slug'),
        );

        $this->travelBack();
    }

    public function test_an_unknown_tile_is_refused(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/mini-apps/not-a-real-app/launch')
            ->assertStatus(422);

        $this->assertSame(0, MiniAppLaunch::query()->count());
    }

    public function test_a_tile_the_admin_withdrew_drops_out_of_the_answer(): void
    {
        $this->seed(MiniAppsSeeder::class);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        [$slug] = $this->slugs(1);
        $this->postJson("/api/v1/mini-apps/{$slug}/launch")->assertOk();

        MiniApp::query()->where('slug', $slug)->update(['is_active' => false]);

        // The row is kept for the day the app returns, but a member is never handed
        // a tile the launcher no longer publishes.
        $this->getJson('/api/v1/mini-apps/recent')
            ->assertOk()
            ->assertJsonPath('data', []);

        $this->assertSame(1, MiniAppLaunch::query()->where('user_id', $user->id)->count());
    }

    public function test_a_refused_launch_cannot_seed_a_tile_the_registry_never_published(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/mini-apps/phantom/launch')->assertStatus(422);

        $this->assertSame(
            [],
            array_column($this->getJson('/api/v1/mini-apps/recent')->json('data'), 'slug'),
        );
    }

    public function test_one_member_never_sees_another_members_habits(): void
    {
        $this->seed(MiniAppsSeeder::class);

        $mine = User::factory()->create();
        $theirs = User::factory()->create();

        [$slug] = $this->slugs(1);

        Sanctum::actingAs($mine);
        $this->postJson("/api/v1/mini-apps/{$slug}/launch")->assertOk();

        Sanctum::actingAs($theirs);
        $this->getJson('/api/v1/mini-apps/recent')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_the_limit_is_bounded(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/mini-apps/recent?limit=999')->assertStatus(422);
        $this->getJson('/api/v1/mini-apps/recent?limit=0')->assertStatus(422);
    }
}
