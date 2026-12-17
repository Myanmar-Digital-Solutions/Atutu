<?php

namespace Tests\Feature;

use App\Modules\Memberships\Http\Controllers\MembershipController;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\MiniApps\Http\Controllers\AreaController;
use App\Modules\Shop\Http\Controllers\CatalogController;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BackendHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_categories_are_cached_and_invalidated_by_admin_changes(): void
    {
        ShopCategory::query()->create([
            'name' => 'Food',
            'slug' => 'food',
            'position' => 0,
            'is_active' => true,
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $first = $this->getJson('/api/shop/categories')->assertOk();
        $this->assertTrue(Cache::has(CatalogController::CATEGORIES_CACHE_KEY));

        $second = $this->getJson('/api/shop/categories')->assertOk();
        $this->assertSame($first->json(), $second->json());

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post('/admin/shop/categories', ['name' => 'Drinks'])
            ->assertRedirect();

        $this->assertFalse(Cache::has(CatalogController::CATEGORIES_CACHE_KEY));

        $third = $this->getJson('/api/shop/categories')->assertOk();
        $this->assertCount(2, $third->json('data'));
    }

    public function test_type_filtered_category_lists_are_invalidated_with_the_base_cache(): void
    {
        ShopCategory::query()->create([
            'name' => 'Music',
            'slug' => 'music',
            'position' => 0,
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $typedKey = CatalogController::CATEGORIES_CACHE_KEY.'.music';
        $this->getJson('/api/shop/categories?type=music')->assertOk();
        $this->assertTrue(Cache::has($typedKey));

        $this->actingAs(User::factory()->admin()->create())
            ->post('/admin/shop/categories', ['name' => 'Drinks'])
            ->assertRedirect();

        $this->assertFalse(Cache::has($typedKey));
    }

    public function test_membership_plans_are_cached_and_invalidated_by_admin_changes(): void
    {
        $plan = MembershipPlan::query()->create([
            'name' => 'Gold',
            'slug' => 'gold',
            'price' => 5000,
            'duration_days' => 30,
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/membership/plans')->assertOk();
        $this->assertTrue(Cache::has(MembershipController::PLANS_CACHE_KEY));

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->delete('/admin/memberships/'.$plan->id)
            ->assertRedirect();

        $this->assertFalse(Cache::has(MembershipController::PLANS_CACHE_KEY));
    }

    public function test_areas_are_cached(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/areas')->assertOk();

        $this->assertTrue(Cache::has(AreaController::CACHE_KEY));
    }

    public function test_pay_code_resolution_is_rate_limited(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $limit = (int) config('atutu.limits.pay_code', 5);

        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->postJson('/api/wallet/pay-code/resolve', [])
                ->assertStatus(422);
        }

        $this->postJson('/api/wallet/pay-code/resolve', [])
            ->assertStatus(429);
    }

    public function test_banned_admins_are_forced_out_of_the_admin_area(): void
    {
        $admin = User::factory()->admin()->banned()->create();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertRedirect(route('admin.login'));
    }
}
