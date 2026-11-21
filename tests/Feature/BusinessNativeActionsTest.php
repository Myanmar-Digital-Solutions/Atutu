<?php

namespace Tests\Feature;

use App\Modules\Dining\Models\DiningVenue;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Book, Menu and Order are Atutu features: reservations come from the Dining
 * venue and food from the linked restaurant vendor, never from `*_url` fields.
 */
class BusinessNativeActionsTest extends TestCase
{
    use RefreshDatabase;

    private function member(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }

    private function business(array $attributes = []): Business
    {
        return Business::query()->create(array_merge([
            'name' => 'Golden Duck Bistro',
            'slug' => 'golden-duck-'.uniqid(),
            'category' => Business::CATEGORY_RESTAURANT,
            'booking_url' => 'https://goldenduckbistro.com/reserve',
            'menu_url' => 'https://goldenduckbistro.com/menu',
            'order_url' => 'https://goldenduckbistro.com/order',
            'is_active' => true,
        ], $attributes));
    }

    private function restaurantVendor(Business $business, array $attributes = []): Vendor
    {
        $vendor = Vendor::query()->create(array_merge([
            'user_id' => User::factory()->create()->id,
            'name' => $business->name,
            'slug' => 'duck-kitchen-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'vendor_type' => Vendor::TYPE_RESTAURANT,
            'commission_rate' => 10,
            'accepts_orders' => true,
            'preparation_minutes' => 15,
            'delivery_minutes' => 25,
            'min_order_amount' => 3000,
            'pickup_enabled' => true,
            'delivery_enabled' => true,
            'shipping_fee' => 800,
        ], $attributes));

        $vendor->businesses()->attach($business->id);

        return $vendor;
    }

    private function venue(array $attributes = []): DiningVenue
    {
        return DiningVenue::query()->create(array_merge([
            'slug' => 'duck-venue-'.uniqid(),
            'name' => 'Golden Duck Bistro',
            'cuisine' => 'Burmese',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'deposit_amount' => 5000,
            'status' => DiningVenue::STATUS_PUBLISHED,
            'published_at' => now(),
        ], $attributes));
    }

    public function test_the_business_detail_payload_carries_native_actions(): void
    {
        $this->member();

        $venue = $this->venue();
        $business = $this->business(['dining_venue_id' => $venue->id]);
        $vendor = $this->restaurantVendor($business);

        $response = $this->getJson('/api/businesses/'.$business->id)->assertOk();

        $response->assertJsonPath('native.book.available', true)
            ->assertJsonPath('native.book.venue_slug', $venue->slug)
            ->assertJsonPath('native.book.deposit_amount', 5000)
            ->assertJsonPath('native.menu.available', true)
            ->assertJsonPath('native.menu.restaurant_slug', $vendor->slug)
            ->assertJsonPath('native.order.available', true)
            ->assertJsonPath('native.order.fulfillment.pickup', true)
            ->assertJsonPath('native.order.fulfillment.delivery', true)
            ->assertJsonPath('native.order.min_order_amount', 3000)
            ->assertJsonPath('native.order.delivery_fee', 800);
    }

    public function test_the_list_endpoint_carries_native_actions_without_extra_queries(): void
    {
        $this->member();

        $venue = $this->venue();
        $business = $this->business(['dining_venue_id' => $venue->id]);
        $vendor = $this->restaurantVendor($business);

        $this->getJson('/api/businesses?category=restaurant')
            ->assertOk()
            ->assertJsonPath('data.0.native.book.venue_slug', $venue->slug)
            ->assertJsonPath('data.0.native.menu.restaurant_slug', $vendor->slug);
    }

    public function test_actions_are_hidden_when_the_business_has_no_native_support(): void
    {
        $this->member();

        $business = $this->business();

        $response = $this->getJson('/api/businesses/'.$business->id)->assertOk();

        $response->assertJsonPath('native.book.available', false)
            ->assertJsonPath('native.menu.available', false)
            ->assertJsonPath('native.order.available', false);
    }

    public function test_a_closed_kitchen_or_draft_venue_disables_only_its_own_action(): void
    {
        $this->member();

        $venue = $this->venue(['status' => DiningVenue::STATUS_DRAFT]);
        $business = $this->business(['dining_venue_id' => $venue->id]);
        $this->restaurantVendor($business, ['accepts_orders' => false]);

        $response = $this->getJson('/api/businesses/'.$business->id)->assertOk();

        $response->assertJsonPath('native.book.available', false)
            ->assertJsonPath('native.menu.available', true)
            ->assertJsonPath('native.order.available', false);
    }
}
