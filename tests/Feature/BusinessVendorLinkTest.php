<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessVendorLinkTest extends TestCase
{
    use RefreshDatabase;

    private function business(array $attributes = []): Business
    {
        return Business::query()->create(array_merge([
            'name' => 'Shwe Kitchen',
            'slug' => 'shwe-kitchen-'.uniqid(),
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => true,
        ], $attributes));
    }

    private function vendor(array $attributes = []): Vendor
    {
        $businessIds = $attributes['business_ids'] ?? [];
        unset($attributes['business_ids']);

        $vendor = Vendor::query()->create(array_merge([
            'user_id' => User::factory()->create()->id,
            'name' => 'Shwe Shop',
            'slug' => 'shwe-shop-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
        ], $attributes));

        if ($businessIds !== []) {
            $vendor->businesses()->attach($businessIds);
        }

        return $vendor;
    }

    private function product(Vendor $vendor, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'vendor_id' => $vendor->id,
            'name' => 'Lacquer Bowl',
            'slug' => 'lacquer-bowl-'.uniqid(),
            'price' => 2000,
            'stock_quantity' => 10,
            'is_active' => true,
        ], $attributes));
    }

    private function assertLinked(Vendor $vendor, Business $business): void
    {
        $this->assertDatabaseHas('business_vendor', [
            'vendor_id' => $vendor->id,
            'business_id' => $business->id,
        ]);
    }

    public function test_business_payloads_expose_the_linked_shop(): void
    {
        $business = $this->business();
        $vendor = $this->vendor(['business_ids' => [$business->id]]);
        $this->product($vendor);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/businesses/{$business->id}")
            ->assertOk()
            ->assertJsonPath('has_shop', true)
            ->assertJsonPath('shops_count', 1)
            ->assertJsonPath('vendor.id', $vendor->id)
            ->assertJsonPath('vendor.slug', $vendor->slug)
            ->assertJsonPath('vendor.products_count', 1)
            ->assertJsonCount(1, 'vendors');

        $this->getJson('/api/businesses?has_shop=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $business->id);

        $this->getJson('/api/businesses?has_shop=1&category=cafe')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_vendor_profile_exposes_every_linked_business(): void
    {
        $user = User::factory()->create();
        $first = $this->business();
        $second = $this->business(['name' => 'Second Place']);
        $this->vendor([
            'user_id' => $user->id,
            'business_ids' => [$first->id, $second->id],
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/vendor')
            ->assertOk()
            ->assertJsonPath('data.business.id', $first->id)
            ->assertJsonPath('data.business.name', $first->name)
            ->assertJsonPath('data.business.slug', $first->slug)
            ->assertJsonCount(2, 'data.businesses')
            ->assertJsonPath('data.businesses.0.id', $first->id)
            ->assertJsonPath('data.businesses.1.id', $second->id);
    }

    public function test_suspended_vendor_hides_the_shop_flag(): void
    {
        $business = $this->business();
        $this->vendor([
            'business_ids' => [$business->id],
            'status' => Vendor::STATUS_SUSPENDED,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/businesses/{$business->id}")
            ->assertOk()
            ->assertJsonPath('has_shop', false);

        $this->getJson('/api/businesses?has_shop=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_business_shop_endpoint_returns_vendor_and_products(): void
    {
        $business = $this->business();
        $vendor = $this->vendor(['business_ids' => [$business->id]]);
        $visible = $this->product($vendor);
        $this->product($vendor, ['is_active' => false]);
        $this->product($this->vendor());

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson("/api/businesses/{$business->id}/shop");

        $response
            ->assertOk()
            ->assertJsonPath('business.id', $business->id)
            ->assertJsonPath('vendor.id', $vendor->id)
            ->assertJsonPath('vendor.products_count', 2)
            ->assertJsonCount(1, 'products.data')
            ->assertJsonPath('products.data.0.id', $visible->id)
            ->assertJsonPath('products.has_more', false);
    }

    public function test_business_shop_endpoint_rejects_missing_or_unavailable_shops(): void
    {
        $withoutVendor = $this->business();

        $suspendedBusiness = $this->business();
        $this->vendor([
            'business_ids' => [$suspendedBusiness->id],
            'status' => Vendor::STATUS_SUSPENDED,
        ]);

        $inactiveBusiness = $this->business(['is_active' => false]);
        $this->vendor(['business_ids' => [$inactiveBusiness->id]]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/businesses/{$withoutVendor->id}/shop")->assertNotFound();
        $this->getJson("/api/businesses/{$suspendedBusiness->id}/shop")->assertNotFound();
        $this->getJson("/api/businesses/{$inactiveBusiness->id}/shop")->assertNotFound();
    }

    public function test_nearby_results_include_the_shop_flag(): void
    {
        $business = $this->business(['latitude' => 16.7746, 'longitude' => 96.1594]);
        $this->vendor(['business_ids' => [$business->id]]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/nearby?lat=16.7746&lng=96.1594')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.has_shop', true);
    }

    public function test_nearby_results_can_be_filtered_to_businesses_with_a_shop(): void
    {
        $withShop = $this->business(['latitude' => 16.7746, 'longitude' => 96.1594]);
        $this->vendor(['business_ids' => [$withShop->id]]);
        $this->business(['latitude' => 16.7746, 'longitude' => 96.1594]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/nearby?lat=16.7746&lng=96.1594')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/nearby?lat=16.7746&lng=96.1594&has_shop=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $withShop->id);
    }

    public function test_admin_can_link_and_unlink_a_business(): void
    {
        $admin = User::factory()->admin()->create();
        $vendor = $this->vendor();
        $business = $this->business();

        $this->actingAs($admin);

        $this->post(route('admin.vendors.business.link', $vendor), ['business_ids' => [$business->id]])
            ->assertRedirect();

        $this->assertLinked($vendor, $business);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.vendor_business_linked']);

        $this->delete(route('admin.vendors.business.unlink', [$vendor, $business]))
            ->assertRedirect();

        $this->assertDatabaseMissing('business_vendor', [
            'vendor_id' => $vendor->id,
            'business_id' => $business->id,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.vendor_business_unlinked']);
    }

    public function test_admin_can_link_multiple_businesses_to_one_shop(): void
    {
        $admin = User::factory()->admin()->create();
        $vendor = $this->vendor();
        $first = $this->business();
        $second = $this->business(['name' => 'Second Place']);

        $this->actingAs($admin);

        $this->post(route('admin.vendors.business.link', $vendor), [
            'business_ids' => [$first->id, $second->id],
        ])->assertRedirect();

        $this->assertSame(2, $vendor->businesses()->count());
        $this->assertLinked($vendor, $first);
        $this->assertLinked($vendor, $second);
    }

    public function test_admin_can_link_multiple_shops_to_the_same_business(): void
    {
        $admin = User::factory()->admin()->create();
        $business = $this->business();
        $first = $this->vendor();
        $this->vendor(['business_ids' => [$business->id]]);

        $this->actingAs($admin);

        $this->post(route('admin.vendors.business.link', $first), ['business_ids' => [$business->id]])
            ->assertRedirect();

        $this->assertLinked($first, $business);
        $this->assertSame(2, $business->vendors()->count());
    }

    public function test_admin_link_rejects_unavailable_businesses_and_is_idempotent(): void
    {
        $admin = User::factory()->admin()->create();
        $vendor = $this->vendor();
        $inactive = $this->business(['is_active' => false]);
        $trashed = $this->business();
        $trashed->delete();
        $active = $this->business();

        $this->actingAs($admin);

        $this->post(route('admin.vendors.business.link', $vendor), ['business_ids' => [$inactive->id]])
            ->assertSessionHasErrors('business_ids');

        $this->post(route('admin.vendors.business.link', $vendor), ['business_ids' => [$trashed->id]])
            ->assertSessionHasErrors('business_ids');

        $this->post(route('admin.vendors.business.link', $vendor), ['business_ids' => [$active->id]])
            ->assertSessionHasNoErrors();

        $this->post(route('admin.vendors.business.link', $vendor), ['business_ids' => [$active->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $vendor->businesses()->count());
    }

    public function test_business_payloads_and_shop_endpoint_include_every_linked_shop(): void
    {
        $business = $this->business();
        $first = $this->vendor(['business_ids' => [$business->id], 'is_verified' => true]);
        $second = $this->vendor(['business_ids' => [$business->id]]);
        $suspended = $this->vendor([
            'business_ids' => [$business->id],
            'status' => Vendor::STATUS_SUSPENDED,
        ]);
        $firstProduct = $this->product($first);
        $secondProduct = $this->product($second);
        $this->product($suspended);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/businesses/{$business->id}")
            ->assertOk()
            ->assertJsonPath('has_shop', true)
            ->assertJsonPath('shops_count', 2)
            ->assertJsonPath('is_verified', true)
            ->assertJsonPath('vendor.id', $first->id)
            ->assertJsonCount(3, 'vendors')
            ->assertJsonPath('vendors.0.id', $first->id)
            ->assertJsonPath('vendors.1.id', $second->id)
            ->assertJsonPath('vendors.2.id', $suspended->id);

        $this->getJson('/api/businesses?has_shop=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $business->id);

        $this->getJson("/api/businesses/{$business->id}/shop")
            ->assertOk()
            ->assertJsonCount(2, 'vendors')
            ->assertJsonPath('vendors.0.id', $first->id)
            ->assertJsonPath('vendors.1.id', $second->id)
            ->assertJsonCount(2, 'products.data')
            ->assertJsonPath('products.data.0.id', $secondProduct->id)
            ->assertJsonPath('products.data.1.id', $firstProduct->id);
    }

    public function test_admin_vendor_page_lists_linked_businesses_and_the_link_form(): void
    {
        $admin = User::factory()->admin()->create();
        $first = $this->business(['name' => 'First Business']);
        $second = $this->business(['name' => 'Second Business']);
        $vendor = $this->vendor([
            'name' => 'Linked Shop',
            'business_ids' => [$first->id, $second->id],
        ]);
        $unlinked = $this->vendor(['name' => 'Unlinked Shop']);

        $this->actingAs($admin)
            ->get(route('admin.vendors.show', $vendor))
            ->assertOk()
            ->assertSee('Linked businesses')
            ->assertSee('First Business')
            ->assertSee('Second Business');

        $this->get(route('admin.vendors.show', $unlinked))
            ->assertOk()
            ->assertSee('A shop can be linked to several businesses')
            ->assertSee('business_ids[]', false);
    }

    public function test_admin_vendor_list_shows_linked_businesses_and_filters_them(): void
    {
        $admin = User::factory()->admin()->create();
        $business = $this->business(['name' => 'Linked Place']);
        $this->vendor(['name' => 'Linked Shop', 'business_ids' => [$business->id]]);
        $this->vendor(['name' => 'Loose Shop']);

        $this->actingAs($admin)
            ->get(route('admin.vendors.index'))
            ->assertOk()
            ->assertSee('Businesses')
            ->assertSee('Linked Place');

        $this->get(route('admin.vendors.index', ['link' => 'linked']))
            ->assertOk()
            ->assertSee('Linked Shop')
            ->assertDontSee('Loose Shop');

        $this->get(route('admin.vendors.index', ['link' => 'unlinked']))
            ->assertOk()
            ->assertSee('Loose Shop')
            ->assertDontSee('Linked Shop');
    }

    public function test_deleting_a_business_removes_only_its_link(): void
    {
        $first = $this->business();
        $second = $this->business(['name' => 'Second Place']);
        $vendor = $this->vendor(['business_ids' => [$first->id, $second->id]]);

        $first->forceDelete();

        $this->assertDatabaseMissing('business_vendor', [
            'vendor_id' => $vendor->id,
            'business_id' => $first->id,
        ]);
        $this->assertLinked($vendor, $second);
    }
}
