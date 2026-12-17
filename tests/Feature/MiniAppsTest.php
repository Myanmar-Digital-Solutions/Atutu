<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MiniAppsTest extends TestCase
{
    use RefreshDatabase;

    private function area(string $slug, float $latitude = 16.7746, float $longitude = 96.1594): Area
    {
        return Area::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'city' => 'Yangon',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'is_active' => true,
        ]);
    }

    private function business(array $attributes = []): Business
    {
        return Business::query()->create(array_merge([
            'name' => 'Test Kitchen',
            'slug' => 'test-kitchen-'.uniqid(),
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => true,
        ], $attributes));
    }

    private function app(array $attributes = []): MiniApp
    {
        return MiniApp::query()->create(array_merge([
            'name' => 'Shop',
            'slug' => 'shop-'.uniqid(),
            'icon' => 'storefront',
            'color' => '#FF6B6B',
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    public function test_the_registry_lists_only_active_mini_apps_in_position_order(): void
    {
        $this->app(['slug' => 'restaurants', 'name' => 'Restaurants', 'position' => 2]);
        $this->app(['slug' => 'shop', 'name' => 'Shop', 'position' => 1]);
        $this->app(['slug' => 'hidden', 'name' => 'Hidden', 'position' => 0, 'is_active' => false]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/mini-apps')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.slug', 'shop')
            ->assertJsonPath('data.1.slug', 'restaurants');
    }

    public function test_businesses_can_be_filtered_by_category_area_and_search(): void
    {
        $downtown = $this->area('downtown');
        $hlaing = $this->area('hlaing');

        $restaurant = $this->business([
            'name' => 'Yangon Tea House',
            'category' => Business::CATEGORY_RESTAURANT,
            'area_id' => $downtown->id,
        ]);
        $this->business([
            'name' => 'Inya Coffee',
            'category' => Business::CATEGORY_CAFE,
            'area_id' => $hlaing->id,
        ]);
        $this->business([
            'name' => 'Hidden Restaurant',
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => false,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/businesses?category=restaurant')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $restaurant->id)
            ->assertJsonPath('data.0.area.slug', 'downtown');

        $this->getJson('/api/v1/businesses?area=hlaing')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Inya Coffee');

        $this->getJson('/api/v1/businesses?q=tea')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Yangon Tea House');

        $this->getJson('/api/v1/businesses?category=hotel')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_business_search_matches_the_burmese_name(): void
    {
        $this->business([
            'name' => 'Shwe Chaung Restaurant',
            'name_local' => 'ရွှေချောင်းစားသောက်ဆိုင်',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/businesses?q='.urlencode('ရွှေချောင်း'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name_local', 'ရွှေချောင်းစားသောက်ဆိုင်');
    }

    public function test_business_detail_only_exposes_current_promotions(): void
    {
        $business = $this->business(['name' => 'Golden Duck Bistro']);

        Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Weekend brunch',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);

        Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Expired offer',
            'starts_at' => now()->subMonth(),
            'ends_at' => now()->subDay(),
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/businesses/'.$business->id)
            ->assertOk()
            ->assertJsonPath('data.id', $business->id)
            ->assertJsonCount(1, 'data.promotions')
            ->assertJsonPath('data.promotions.0.title', 'Weekend brunch');

        $business->forceFill(['is_active' => false])->save();

        $this->getJson('/api/v1/businesses/'.$business->id)->assertNotFound();
    }

    public function test_promotions_endpoint_hides_expired_and_inactive_offers(): void
    {
        $business = $this->business();

        $active = Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Active offer',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'is_active' => true,
        ]);

        Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Upcoming offer',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addMonth(),
            'is_active' => true,
        ]);

        Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Expired offer',
            'starts_at' => now()->subMonth(),
            'ends_at' => now()->subDay(),
            'is_active' => true,
        ]);

        Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Disabled offer',
            'is_active' => false,
        ]);

        $hiddenBusiness = $this->business(['is_active' => false]);
        Promotion::query()->create([
            'business_id' => $hiddenBusiness->id,
            'title' => 'Hidden business offer',
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/promotions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id)
            ->assertJsonPath('data.0.business.name', 'Test Kitchen');
    }

    public function test_areas_report_their_visible_business_counts(): void
    {
        $downtown = $this->area('downtown');
        $this->area('hlaing');

        $this->business(['area_id' => $downtown->id]);
        $this->business(['area_id' => $downtown->id]);
        $this->business(['area_id' => $downtown->id, 'is_active' => false]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/areas')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.slug', 'downtown')
            ->assertJsonPath('data.0.business_count', 2)
            ->assertJsonPath('data.0.restaurant_count', 2)
            ->assertJsonPath('data.1.business_count', 0);
    }

    public function test_the_area_directory_is_not_served_stale_after_a_listing_or_area_changes(): void
    {
        $downtown = $this->area('downtown');
        $business = $this->business(['area_id' => $downtown->id]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/areas')->assertJsonPath('data.0.business_count', 1);

        $business->forceFill(['is_active' => false])->save();

        $this->getJson('/api/v1/areas')->assertJsonPath('data.0.business_count', 0);

        $downtown->forceFill(['name' => 'Downtown Yangon'])->save();

        $this->getJson('/api/v1/areas')->assertJsonPath('data.0.name', 'Downtown Yangon');
    }

    public function test_nearby_sorts_by_distance_and_respects_the_radius(): void
    {
        $near = $this->business(['name' => 'Near Cafe', 'latitude' => 16.7750, 'longitude' => 96.1598]);
        $mid = $this->business(['name' => 'Mid Cafe', 'latitude' => 16.7830, 'longitude' => 96.1650]);
        $this->business(['name' => 'Far Cafe', 'latitude' => 17.5000, 'longitude' => 96.5000]);
        $this->business(['name' => 'No Location Cafe']);

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/nearby?lat=16.7746&lng=96.1594&radius_km=3')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('data.1.id', $mid->id)
            ->assertJsonPath('meta.center.radius_km', 3);

        $first = (float) $response->json('data.0.distance_km');
        $second = (float) $response->json('data.1.distance_km');

        $this->assertGreaterThan($first, $second);
        $this->assertLessThan(3, $second);
    }

    public function test_businesses_can_be_sorted_and_filtered_by_price_and_open_state(): void
    {
        $openHours = [
            'mon' => '00:00-23:59',
            'tue' => '00:00-23:59',
            'wed' => '00:00-23:59',
            'thu' => '00:00-23:59',
            'fri' => '00:00-23:59',
            'sat' => '00:00-23:59',
            'sun' => '00:00-23:59',
        ];

        $this->business(['name' => 'Budget Open', 'rating' => 3.2, 'price_level' => 1, 'opening_hours' => $openHours]);
        $this->business(['name' => 'Premium Open', 'rating' => 4.9, 'price_level' => 3, 'opening_hours' => $openHours]);
        $this->business(['name' => 'Closed Premium', 'rating' => 4.7, 'price_level' => 3]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/businesses?sort=rating')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Premium Open')
            ->assertJsonPath('data.1.name', 'Closed Premium');

        $this->getJson('/api/v1/businesses?sort=price')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Budget Open');

        $this->getJson('/api/v1/businesses?price_level=3')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/businesses?open_now=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.is_open_now', true)
            ->assertJsonPath('data.0.today_hours', '00:00-23:59');
    }

    public function test_businesses_support_rating_promotion_city_and_distance_filters(): void
    {
        $downtown = $this->area('downtown');
        $this->area('hlaing', 16.9000, 96.2000);

        $near = $this->business([
            'name' => 'Near Noodles',
            'rating' => 4.6,
            'area_id' => $downtown->id,
            'latitude' => 16.7750,
            'longitude' => 96.1598,
        ]);
        $far = $this->business([
            'name' => 'Far Noodles',
            'rating' => 4.2,
            'area_id' => $downtown->id,
            'latitude' => 16.9000,
            'longitude' => 96.2000,
        ]);
        $lowRated = $this->business([
            'name' => 'Low Rated',
            'rating' => 3.1,
            'area_id' => $downtown->id,
            'latitude' => 16.7850,
            'longitude' => 96.1650,
        ]);

        Promotion::query()->create([
            'business_id' => $near->id,
            'title' => 'Weekend deal',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/businesses?min_rating=4')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['name' => 'Low Rated']);

        $this->getJson('/api/v1/businesses?has_promotions=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $near->id);

        $this->getJson('/api/v1/businesses?city=Yangon')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->getJson('/api/v1/businesses?lat=16.7746&lng=96.1594&sort=distance')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('data.1.id', $lowRated->id)
            ->assertJsonPath('data.2.id', $far->id);

        $this->getJson('/api/v1/businesses?lat=16.7746&lng=96.1594&radius_km=0.5')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $near->id);
    }

    public function test_businesses_and_reviews_support_offset_paging_and_rating_filters(): void
    {
        $first = $this->business(['name' => 'Alpha Cafe']);
        $this->business(['name' => 'Bravo Cafe']);
        $this->business(['name' => 'Charlie Cafe']);

        $reviewer = User::factory()->create();

        foreach ([5, 4, 3] as $rating) {
            BusinessReview::query()->create([
                'business_id' => $first->id,
                'user_id' => User::factory()->create()->id,
                'rating' => $rating,
                'comment' => null,
            ]);
        }

        Sanctum::actingAs($reviewer);

        $this->getJson('/api/v1/businesses?sort=name&page=2&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bravo Cafe')
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.has_more', true);

        $this->getJson("/api/v1/businesses/{$first->id}/reviews?rating=4&sort=highest")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.rating', 4)
            ->assertJsonPath('meta.filtered_count', 1)
            ->assertJsonPath('meta.rating', 4)
            ->assertJsonPath('meta.rating_count', 3);

        $this->getJson("/api/v1/businesses/{$first->id}/reviews?sort=lowest&page=1&limit=2")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.rating', 3)
            ->assertJsonPath('data.1.rating', 4)
            ->assertJsonPath('meta.has_more', true);
    }

    public function test_nearby_supports_rating_promotion_filters_and_paging(): void
    {
        $deal = $this->business([
            'name' => 'Deal Cafe',
            'rating' => 4.8,
            'latitude' => 16.7750,
            'longitude' => 96.1598,
        ]);
        $plain = $this->business([
            'name' => 'Plain Cafe',
            'rating' => 3.4,
            'latitude' => 16.7751,
            'longitude' => 96.1599,
        ]);

        Promotion::query()->create([
            'business_id' => $deal->id,
            'title' => 'Happy hour',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/nearby?lat=16.7746&lng=96.1594&radius_km=5&min_rating=4')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $deal->id);

        $this->getJson('/api/v1/nearby?lat=16.7746&lng=96.1594&radius_km=5&has_promotions=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $deal->id);

        $this->getJson('/api/v1/nearby?lat=16.7746&lng=96.1594&radius_km=5&page=2&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.has_more', false);
    }

    public function test_promotions_can_be_filtered_by_business_category(): void
    {
        $restaurant = $this->business(['name' => 'Noodle House', 'category' => Business::CATEGORY_RESTAURANT]);
        $cafe = $this->business(['name' => 'Lake Coffee', 'category' => Business::CATEGORY_CAFE]);

        Promotion::query()->create([
            'business_id' => $restaurant->id,
            'title' => 'Noodle deal',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);
        Promotion::query()->create([
            'business_id' => $cafe->id,
            'title' => 'Coffee deal',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/promotions?category=restaurant')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Noodle deal');

        $this->getJson('/api/v1/promotions?q=coffee')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Coffee deal');
    }

    public function test_nearby_defaults_to_the_viewers_saved_location(): void
    {
        $near = $this->business(['name' => 'Near Cafe', 'latitude' => 16.7750, 'longitude' => 96.1598]);
        $this->business(['name' => 'Far Cafe', 'latitude' => 17.5000, 'longitude' => 96.5000]);
        $this->business(['name' => 'No Location Cafe']);

        Sanctum::actingAs(User::factory()->create([
            'location_lat' => 16.7746,
            'location_lng' => 96.1594,
        ]));

        $this->getJson('/api/v1/nearby?radius_km=3')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('meta.center.source', 'profile')
            ->assertJsonPath('meta.center.radius_km', 3);
    }

    public function test_nearby_requires_a_center_when_no_location_is_known(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/nearby')->assertUnprocessable();

        $this->assertArrayHasKey('lat', (array) $response->json('error.details'));
    }

    public function test_nearby_filters_businesses_by_city(): void
    {
        $yangon = $this->area('downtown');
        $mandalay = Area::query()->create([
            'name' => 'Chan Aye Thar Zan',
            'slug' => 'chan-aye-thar-zan',
            'city' => 'Mandalay',
            'latitude' => 21.9750,
            'longitude' => 96.0836,
            'is_active' => true,
        ]);

        $this->business([
            'name' => 'Yangon Cafe',
            'area_id' => $yangon->id,
            'latitude' => 16.7750,
            'longitude' => 96.1598,
        ]);

        $mandalayCafe = $this->business([
            'name' => 'Mandalay Cafe',
            'area_id' => $mandalay->id,
            'latitude' => 21.9755,
            'longitude' => 96.0840,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/nearby?lat=21.9750&lng=96.0836&radius_km=3&city=Mandalay')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mandalayCafe->id);
    }

    public function test_nearby_accepts_the_documented_coordinate_and_radius_aliases(): void
    {
        $near = $this->business(['name' => 'Near Cafe', 'latitude' => 16.7750, 'longitude' => 96.1598]);
        $this->business(['name' => 'Far Cafe', 'latitude' => 17.5000, 'longitude' => 96.5000]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/nearby?latitude=16.7746&longitude=96.1594&radius=3')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('meta.center.radius_km', 3)
            ->assertJsonPath('meta.center.source', 'request');
    }

    public function test_nearby_centres_on_the_saved_city_when_coordinates_are_missing(): void
    {
        $near = $this->business(['name' => 'Yangon Cafe', 'latitude' => 16.8420, 'longitude' => 96.1740]);
        $this->business(['name' => 'Mandalay Cafe', 'latitude' => 21.9755, 'longitude' => 96.0840]);

        Sanctum::actingAs(User::factory()->create([
            'location' => 'Yangon, Myanmar',
        ]));

        $this->getJson('/api/v1/nearby?radius_km=5')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('meta.center.city', 'Yangon')
            ->assertJsonPath('meta.center.source', 'profile');
    }

    public function test_nearby_centres_on_a_requested_city_without_coordinates(): void
    {
        $mandalay = Area::query()->create([
            'name' => 'Chan Aye Thar Zan',
            'slug' => 'chan-aye-thar-zan',
            'city' => 'Mandalay',
            'latitude' => 21.9750,
            'longitude' => 96.0836,
            'is_active' => true,
        ]);

        $near = $this->business([
            'name' => 'Mandalay Cafe',
            'area_id' => $mandalay->id,
            'latitude' => 21.9755,
            'longitude' => 96.0840,
        ]);

        $this->business(['name' => 'Yangon Cafe', 'latitude' => 16.8420, 'longitude' => 96.1740]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/nearby?city=Mandalay&radius_km=5')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('meta.center.city', 'Mandalay')
            ->assertJsonPath('meta.center.source', 'request');
    }

    public function test_business_taxonomy_endpoint_exposes_directory_options(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/businesses/taxonomy')
            ->assertOk()
            ->assertJsonPath('data.categories.0.value', 'restaurant')
            ->assertJsonPath('data.categories.0.subcategories.0.value', 'burmese')
            ->assertJsonPath('data.business_types.0.value', 'independent')
            ->assertJsonPath('data.opening_hours.examples.3', '24h');

        $payload = $this->getJson('/api/v1/businesses/taxonomy')->json('data');
        $categories = collect($payload['categories']);

        $this->assertContains('beauty', $categories->pluck('value')->all());
        $this->assertContains(
            'farmers_market',
            collect($categories->firstWhere('value', 'market')['subcategories'])->pluck('value')->all(),
        );
        $this->assertContains('atutu_wallet', collect($payload['payment_methods'])->pluck('value')->all());
        $this->assertContains('free_parking', collect($payload['amenities'])->pluck('value')->all());
        $this->assertContains('ATT', collect($payload['currencies'])->pluck('value')->all());
        $this->assertContains('smart_casual', collect($payload['dress_codes'])->pluck('value')->all());
        $this->assertContains('lively', collect($payload['noise_levels'])->pluck('value')->all());
        $this->assertContains('outdoor_only', collect($payload['smoking_policies'])->pluck('value')->all());
        $this->assertContains('not_allowed', collect($payload['pet_policies'])->pluck('value')->all());
        $this->assertContains('shan', collect($payload['languages'])->pluck('value')->all());
        $this->assertSame('Smart casual', collect($payload['dress_codes'])->firstWhere('value', 'smart_casual')['label']);
    }

    public function test_businesses_can_be_filtered_by_taxonomy_tags_amenities_and_payments(): void
    {
        $family = $this->business([
            'name' => 'Holly Wood',
            'subcategory' => 'family_restaurant',
            'business_type' => 'family_owned',
            'tags' => ['family', 'burmese'],
            'amenities' => ['parking', 'wifi'],
            'payment_methods' => ['cash', 'kbz_pay'],
        ]);

        $chain = $this->business([
            'name' => 'Shan Noodle Chain',
            'subcategory' => 'shan',
            'business_type' => 'chain',
            'tags' => ['noodles'],
            'amenities' => ['outdoor_seating'],
            'payment_methods' => ['wave_money'],
        ]);

        $this->business(['name' => 'Corner Shop', 'category' => Business::CATEGORY_RETAIL]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/businesses?subcategory=family_restaurant')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $family->id);

        $this->getJson('/api/v1/businesses?business_type=chain')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $chain->id);

        $this->getJson('/api/v1/businesses?tag=burmese')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $family->id);

        $this->getJson('/api/v1/businesses?amenity=outdoor_seating')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $chain->id);

        $this->getJson('/api/v1/businesses?payment_method=kbz_pay')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $family->id);

        $this->getJson('/api/v1/businesses?category=restaurant&subcategory=burmese')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_business_detail_exposes_taxonomy_hours_and_payment_details(): void
    {
        $business = $this->business([
            'name' => 'Holly Wood',
            'subcategory' => 'family_restaurant',
            'business_type' => 'family_owned',
            'tags' => ['family', 'burmese'],
            'services' => ['dine_in', 'takeaway'],
            'amenities' => ['parking', 'wifi'],
            'payment_methods' => ['cash', 'kbz_pay'],
            'price_level' => 2,
            'price_range_min' => 0,
            'price_range_max' => 1000000,
            'established_year' => 2015,
            'timezone' => 'Asia/Yangon',
            'opening_hours' => array_fill_keys(Business::DAY_KEYS, '24h'),
            'hours_note' => 'Birthday parties welcome',
            'special_hours' => ['2026-12-25' => 'closed'],
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/businesses/'.$business->id)
            ->assertOk()
            ->assertJsonPath('data.subcategory', 'family_restaurant')
            ->assertJsonPath('data.subcategory_label', 'Family restaurant')
            ->assertJsonPath('data.business_type_label', 'Family-owned')
            ->assertJsonPath('data.price_range_label', '0 - 1,000,000')
            ->assertJsonPath('data.established_year', 2015)
            ->assertJsonPath('data.timezone', 'Asia/Yangon')
            ->assertJsonPath('data.hours_note', 'Birthday parties welcome')
            ->assertJsonPath('data.payment_methods.0', 'Cash')
            ->assertJsonPath('data.payment_methods.1', 'KBZPay')
            ->assertJsonPath('data.services.0', 'Dine In')
            ->assertJsonPath('data.amenities.0', 'Parking')
            ->assertJsonPath('data.tags.0', 'Family')
            ->assertJsonPath('data.today_hours', '24 hours')
            ->assertJsonPath('data.is_open_now', true)
            ->assertJsonPath('data.is_open_24h', true)
            ->assertJsonPath('data.opening_status.today_label', '24 hours')
            ->assertJsonCount(7, 'data.weekly_hours')
            ->assertJsonPath('data.weekly_hours.0.label', 'Monday')
            ->assertJsonPath('data.weekly_hours.0.is_open_24h', true);
    }

    public function test_business_detail_exposes_extended_profile_fields(): void
    {
        $business = $this->business([
            'name' => 'Holly Wood',
            'email' => 'hello@hollywood.test',
            'secondary_phone' => '+95 9 111 222 333',
            'whatsapp' => '+95 9 442 473 617',
            'line_id' => '@hollywood',
            'contact_note' => 'Message us on LINE for reservations.',
            'facebook_url' => 'facebook.com/hollywood',
            'instagram_url' => 'https://instagram.com/hollywood',
            'tiktok_url' => 'tiktok.com/@hollywood',
            'telegram_url' => 't.me/hollywood',
            'booking_url' => 'booking.example.com/reserve',
            'menu_url' => 'menu.example.com',
            'order_url' => 'https://order.example.com/hollywood',
            'video_url' => 'youtube.com/watch?v=1',
            'virtual_tour_url' => 'tour.example.com',
            'menu_images' => ['/storage/menu-1.jpg', 'https://cdn.example.com/menu-2.jpg'],
            'landmark' => 'Behind Tachileik Hotel',
            'plus_code' => '7M9V+2X Tachileik',
            'directions_note' => 'Entrance on the east side.',
            'parking_note' => 'Free parking for 20 cars.',
            'currency' => 'ATT',
            'average_cost' => 12000,
            'price_note' => 'Prices include service charge.',
            'payment_note' => 'Cards accepted above 10,000 ATT.',
            'cancellation_policy' => 'Free cancellation up to 2 hours before.',
            'seating_capacity' => 120,
            'rooms_count' => 4,
            'check_in_time' => '14:00',
            'check_out_time' => '12:00',
            'dress_code' => 'smart_casual',
            'noise_level' => 'lively',
            'smoking_policy' => 'outdoor_only',
            'pet_policy' => 'not_allowed',
            'languages' => ['burmese', 'english', 'shan'],
            'highlights' => ['Whole roasted duck', 'Birthday party setup'],
            'awards' => ['Tachileik Favourite 2025'],
            'certifications' => ['Food safety certified'],
            'owner_name' => 'U Aung Myint',
            'source_url' => 'mytcl.biz/public/businesses/holly-wood',
            'last_verified_at' => CarbonImmutable::parse('2026-11-11 09:30:00'),
        ]);

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/businesses/'.$business->id)->assertOk();

        $response
            ->assertJsonPath('data.email', 'hello@hollywood.test')
            ->assertJsonPath('data.whatsapp', '+95 9 442 473 617')
            ->assertJsonPath('data.whatsapp_url', 'https://wa.me/959442473617')
            ->assertJsonPath('data.line_id', '@hollywood')
            ->assertJsonPath('data.social_links.0.key', 'facebook')
            ->assertJsonPath('data.social_links.0.url', 'https://facebook.com/hollywood')
            ->assertJsonPath('data.facebook_url', 'https://facebook.com/hollywood')
            ->assertJsonPath('data.instagram_url', 'https://instagram.com/hollywood')
            ->assertJsonPath('data.booking_url', 'https://booking.example.com/reserve')
            ->assertJsonPath('data.menu_url', 'https://menu.example.com')
            ->assertJsonPath('data.order_url', 'https://order.example.com/hollywood')
            ->assertJsonPath('data.video_url', 'https://youtube.com/watch?v=1')
            ->assertJsonPath('data.virtual_tour_url', 'https://tour.example.com')
            ->assertJsonCount(6, 'data.social_links')
            ->assertJsonCount(2, 'data.menu_images')
            ->assertJsonPath('data.menu_images.1', 'https://cdn.example.com/menu-2.jpg')
            ->assertJsonPath('data.landmark', 'Behind Tachileik Hotel')
            ->assertJsonPath('data.plus_code', '7M9V+2X Tachileik')
            ->assertJsonPath('data.directions_note', 'Entrance on the east side.')
            ->assertJsonPath('data.parking_note', 'Free parking for 20 cars.')
            ->assertJsonPath('data.currency', 'ATT')
            ->assertJsonPath('data.average_cost', 12000)
            ->assertJsonPath('data.average_cost_label', '12,000 ATT')
            ->assertJsonPath('data.price_note', 'Prices include service charge.')
            ->assertJsonPath('data.payment_note', 'Cards accepted above 10,000 ATT.')
            ->assertJsonPath('data.cancellation_policy', 'Free cancellation up to 2 hours before.')
            ->assertJsonPath('data.seating_capacity', 120)
            ->assertJsonPath('data.rooms_count', 4)
            ->assertJsonPath('data.check_in_time', '14:00')
            ->assertJsonPath('data.check_out_time', '12:00')
            ->assertJsonPath('data.check_in_out_label', 'Check-in 14:00 · Check-out 12:00')
            ->assertJsonPath('data.dress_code_label', 'Smart casual')
            ->assertJsonPath('data.noise_level_label', 'Lively')
            ->assertJsonPath('data.smoking_policy_label', 'Outdoor only')
            ->assertJsonPath('data.pet_policy_label', 'Not allowed')
            ->assertJsonPath('data.languages.0', 'Burmese')
            ->assertJsonPath('data.languages.2', 'Shan')
            ->assertJsonPath('data.highlights.0', 'Whole roasted duck')
            ->assertJsonPath('data.awards.0', 'Tachileik Favourite 2025')
            ->assertJsonPath('data.certifications.0', 'Food safety certified')
            ->assertJsonPath('data.owner_name', 'U Aung Myint')
            ->assertJsonPath('data.source_url', 'https://mytcl.biz/public/businesses/holly-wood');

        $this->assertSame('/storage/menu-1.jpg', parse_url($response->json('data.menu_images.0'), PHP_URL_PATH));
        $this->assertStringStartsWith('2026-11-11T09:30:00', $response->json('data.last_verified_at'));
    }

    public function test_opening_hours_support_multi_slots_and_overnight_windows(): void
    {
        $split = $this->business([
            'timezone' => 'Asia/Yangon',
            'opening_hours' => array_fill_keys(Business::DAY_KEYS, '09:00-14:00,17:00-21:00'),
        ]);

        $midday = $split->hoursStatus(CarbonImmutable::parse('2026-03-02 12:30', 'Asia/Yangon'));
        $this->assertTrue($midday['is_open']);
        $this->assertSame('Open now · Closes 14:00', $midday['label']);

        $afternoon = $split->hoursStatus(CarbonImmutable::parse('2026-03-02 15:00', 'Asia/Yangon'));
        $this->assertFalse($afternoon['is_open']);
        $this->assertSame('Closed · Opens 17:00', $afternoon['label']);

        $evening = $split->hoursStatus(CarbonImmutable::parse('2026-03-02 18:15', 'Asia/Yangon'));
        $this->assertTrue($evening['is_open']);
        $this->assertSame('Open now · Closes 21:00', $evening['label']);

        $overnight = $this->business([
            'timezone' => 'Asia/Yangon',
            'opening_hours' => array_fill_keys(Business::DAY_KEYS, '22:00-02:00'),
        ]);

        $late = $overnight->hoursStatus(CarbonImmutable::parse('2026-03-02 23:00', 'Asia/Yangon'));
        $this->assertTrue($late['is_open']);
        $this->assertSame('02:00 (+1d)', $late['closes_at']);

        $afterMidnight = $overnight->hoursStatus(CarbonImmutable::parse('2026-03-03 01:00', 'Asia/Yangon'));
        $this->assertTrue($afterMidnight['is_open']);
        $this->assertSame('Open now · Closes 02:00', $afterMidnight['label']);
    }

    public function test_opening_hours_support_24h_closed_days_and_special_overrides(): void
    {
        $always = $this->business([
            'timezone' => 'Asia/Yangon',
            'opening_hours' => array_fill_keys(Business::DAY_KEYS, '24h'),
        ]);

        $status = $always->hoursStatus(CarbonImmutable::parse('2026-03-02 03:00', 'Asia/Yangon'));
        $this->assertTrue($status['is_open']);
        $this->assertSame('Open 24 hours', $status['label']);

        $weekly = $always->weeklyHours(CarbonImmutable::parse('2026-03-02 12:00', 'Asia/Yangon'));
        $this->assertTrue($weekly[0]['is_open_24h']);
        $this->assertSame('24 hours', $weekly[0]['value']);

        $holiday = $this->business([
            'timezone' => 'Asia/Yangon',
            'opening_hours' => array_fill_keys(Business::DAY_KEYS, '10:00-23:00'),
            'special_hours' => [
                '2026-03-02' => 'closed',
                '2026-03-03' => ['open' => '12:00', 'close' => '16:00'],
                '2026-03-04' => ['date' => '2026-03-04', 'hours' => '11:00-15:00'],
            ],
        ]);

        $closed = $holiday->hoursStatus(CarbonImmutable::parse('2026-03-02 12:00', 'Asia/Yangon'));
        $this->assertFalse($closed['is_open']);
        $this->assertTrue($closed['is_special']);
        $this->assertSame('Closed', $closed['today_label']);
        $this->assertSame('Closed · Opens Tue 12:00', $closed['label']);

        $special = $holiday->hoursStatus(CarbonImmutable::parse('2026-03-03 13:00', 'Asia/Yangon'));
        $this->assertTrue($special['is_open']);
        $this->assertTrue($special['is_special']);
        $this->assertSame('12:00-16:00', $special['today']);
        $this->assertSame('Open now · Closes 16:00', $special['label']);

        $entry = $holiday->hoursStatus(CarbonImmutable::parse('2026-03-04 12:00', 'Asia/Yangon'));
        $this->assertTrue($entry['is_open']);
        $this->assertSame('11:00-15:00', $entry['today']);

        $outside = $holiday->hoursStatus(CarbonImmutable::parse('2026-03-04 16:00', 'Asia/Yangon'));
        $this->assertFalse($outside['is_open']);
        $this->assertSame('Closed · Opens Thu 10:00', $outside['label']);
    }

    public function test_mini_app_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/mini-apps')->assertUnauthorized();
        $this->getJson('/api/v1/businesses')->assertUnauthorized();
        $this->getJson('/api/v1/promotions')->assertUnauthorized();
        $this->getJson('/api/v1/areas')->assertUnauthorized();
        $this->getJson('/api/v1/nearby?lat=16.7&lng=96.1')->assertUnauthorized();
    }
}
