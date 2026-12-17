<?php

namespace Tests\Feature;

use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseLesson;
use App\Modules\Learning\Models\CourseReview;
use App\Modules\Learning\Models\CourseSection;
use App\Modules\Learning\Models\InstructorProfile;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceListingImage;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminConsoleModulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_learning_admin_pages_render_and_actions_work(): void
    {
        $admin = User::factory()->admin()->create();

        $instructor = User::factory()->create(['name' => 'Tutor One']);
        InstructorProfile::query()->create([
            'user_id' => $instructor->id,
            'headline' => 'Laravel tutor',
            'bio' => 'Teaches backend development.',
            'website' => 'https://example.com/tutor',
        ]);

        $course = Course::query()->create([
            'user_id' => $instructor->id,
            'title' => 'Laravel Basics',
            'slug' => 'laravel-basics',
            'subtitle' => 'Learn the framework',
            'description' => 'A practical introduction to Laravel.',
            'category' => Course::CATEGORY_DEVELOPMENT,
            'level' => Course::LEVEL_BEGINNER,
            'language' => 'English',
            'price' => 5000,
            'currency' => 'ATT',
            'outcomes' => ['Build a Laravel app'],
            'requirements' => ['Basic PHP'],
            'audience' => ['Backend developers'],
            'lessons_count' => 1,
            'total_duration_seconds' => 600,
            'students_count' => 1,
            'rating_avg' => 4.5,
            'reviews_count' => 1,
            'is_published' => true,
            'is_featured' => true,
            'published_at' => now(),
        ]);

        $section = CourseSection::query()->create([
            'course_id' => $course->id,
            'title' => 'Getting started',
            'position' => 0,
        ]);

        CourseLesson::query()->create([
            'course_id' => $course->id,
            'course_section_id' => $section->id,
            'title' => 'Install Laravel',
            'video_url' => 'https://example.com/video.mp4',
            'duration_seconds' => 600,
            'is_preview' => true,
            'position' => 0,
        ]);

        $student = User::factory()->create(['name' => 'Student One']);

        $enrollment = CourseEnrollment::query()->create([
            'course_id' => $course->id,
            'user_id' => $student->id,
            'price_paid' => 5000,
            'currency' => 'ATT',
            'progress_percent' => 40,
            'enrolled_at' => now(),
        ]);

        CourseReview::query()->create([
            'course_id' => $course->id,
            'user_id' => $student->id,
            'rating' => 5,
            'comment' => 'Great course.',
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.learning.index'))->assertOk()->assertSee('Laravel Basics');
        $this->get(route('admin.learning.courses'))->assertOk()->assertSee('Laravel Basics');
        $this->get(route('admin.learning.courses', [
            'q' => 'Laravel',
            'state' => 'published',
            'category' => Course::CATEGORY_DEVELOPMENT,
            'level' => Course::LEVEL_BEGINNER,
            'sort' => 'revenue',
            'from' => now()->subDays(7)->toDateString(),
            'to' => now()->toDateString(),
        ]))->assertOk()->assertSee('Laravel Basics');
        $this->get(route('admin.learning.courses', ['state' => 'trashed']))->assertOk();
        $this->get(route('admin.learning.courses.show', $course))->assertOk()->assertSee('Getting started');
        $this->get(route('admin.learning.instructors', ['q' => 'Tutor One']))->assertOk()->assertSee('Tutor One');
        $this->get(route('admin.learning.instructors.show', $instructor))->assertOk()->assertSee('Laravel tutor');
        $this->get(route('admin.learning.enrollments', ['q' => 'Laravel', 'status' => 'active']))->assertOk()->assertSee('Student One');

        $this->get(route('admin.learning.courses.export'))->assertOk();
        $this->get(route('admin.learning.enrollments.export'))->assertOk();

        $this->post(route('admin.learning.courses.publish', $course))->assertRedirect();
        $this->assertFalse($course->fresh()->is_published);

        $this->post(route('admin.learning.courses.feature', $course))->assertRedirect();
        $this->assertFalse($course->fresh()->is_featured);

        $this->delete(route('admin.learning.courses.destroy', $course))->assertRedirect();
        $this->assertSoftDeleted('courses', ['id' => $course->id]);

        $this->post(route('admin.learning.courses.restore', $course->id))->assertRedirect();
        $this->assertNotSoftDeleted('courses', ['id' => $course->id]);

        $this->assertDatabaseHas('course_enrollments', ['id' => $enrollment->id]);
    }

    public function test_marketplace_admin_pages_render_and_actions_work(): void
    {
        $admin = User::factory()->admin()->create();

        $seller = User::factory()->create(['name' => 'Seller One']);

        $listing = MarketplaceListing::query()->create([
            'user_id' => $seller->id,
            'title' => 'Used Laptop',
            'slug' => 'used-laptop',
            'description' => 'A reliable laptop.',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_COMPUTERS,
            'condition' => MarketplaceListing::CONDITION_GOOD,
            'price_type' => MarketplaceListing::PRICE_NEGOTIABLE,
            'price' => 450000,
            'currency' => 'ATT',
            'brand' => 'Dell',
            'model' => 'XPS 13',
            'quantity' => 1,
            'location' => 'Yangon',
            'contact_phone' => '+959111111111',
            'delivery_options' => [MarketplaceListing::DELIVERY_PICKUP],
            'status' => MarketplaceListing::STATUS_ACTIVE,
            'is_featured' => true,
            'views_count' => 12,
            'favorites_count' => 3,
            'offers_count' => 1,
            'expires_at' => now()->addWeek(),
        ]);

        MarketplaceListingImage::query()->create([
            'marketplace_listing_id' => $listing->id,
            'path' => 'marketplace/'.$seller->id.'/'.$listing->id.'/photo.jpg',
            'position' => 0,
        ]);

        $buyer = User::factory()->create(['name' => 'Buyer One']);

        $offer = MarketplaceOffer::query()->create([
            'marketplace_listing_id' => $listing->id,
            'user_id' => $buyer->id,
            'amount' => 420000,
            'currency' => 'ATT',
            'message' => 'Can pick up today.',
            'status' => MarketplaceOffer::STATUS_PENDING,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.marketplace.index'))->assertOk()->assertSee('Used Laptop');
        $this->get(route('admin.marketplace.listings'))->assertOk()->assertSee('Used Laptop');
        $this->get(route('admin.marketplace.listings', [
            'q' => 'Laptop',
            'state' => 'active',
            'type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_COMPUTERS,
            'price_type' => MarketplaceListing::PRICE_NEGOTIABLE,
            'sort' => 'views',
            'from' => now()->subDays(7)->toDateString(),
            'to' => now()->toDateString(),
        ]))->assertOk()->assertSee('Used Laptop');
        $this->get(route('admin.marketplace.listings.show', $listing))->assertOk()->assertSee('Used Laptop');
        $this->get(route('admin.marketplace.offers', ['q' => 'Laptop', 'status' => MarketplaceOffer::STATUS_PENDING]))->assertOk()->assertSee('Buyer One');
        $this->get(route('admin.marketplace.sellers', ['q' => 'Seller One']))->assertOk()->assertSee('Seller One');

        $this->get(route('admin.marketplace.listings.export'))->assertOk();
        $this->get(route('admin.marketplace.offers.export'))->assertOk();

        $this->post(route('admin.marketplace.listings.status', $listing), ['status' => MarketplaceListing::STATUS_PAUSED])
            ->assertRedirect();
        $this->assertSame(MarketplaceListing::STATUS_PAUSED, $listing->fresh()->status);

        $this->post(route('admin.marketplace.listings.feature', $listing))->assertRedirect();
        $this->assertFalse($listing->fresh()->is_featured);

        $this->post(route('admin.marketplace.offers.status', $offer), ['status' => MarketplaceOffer::STATUS_ACCEPTED])
            ->assertRedirect();
        $this->assertSame(MarketplaceOffer::STATUS_ACCEPTED, $offer->fresh()->status);

        $this->delete(route('admin.marketplace.listings.destroy', $listing))->assertRedirect();
        $this->assertDatabaseMissing('marketplace_listings', ['id' => $listing->id]);
        $this->assertDatabaseMissing('marketplace_offers', ['id' => $offer->id]);
    }

    public function test_miniapps_admin_pages_render_and_actions_work(): void
    {
        $admin = User::factory()->admin()->create();

        $app = MiniApp::query()->create([
            'slug' => 'shop',
            'name' => 'Shop',
            'description' => 'Buy from local vendors.',
            'icon' => 'storefront',
            'color' => '#FF6B6B',
            'position' => 0,
            'is_active' => true,
        ]);

        $area = Area::query()->create([
            'name' => 'Downtown',
            'slug' => 'downtown',
            'city' => 'Yangon',
            'latitude' => 16.7746,
            'longitude' => 96.1594,
            'position' => 0,
            'is_active' => true,
        ]);

        $business = Business::query()->create([
            'name' => 'Test Kitchen',
            'slug' => 'test-kitchen',
            'category' => Business::CATEGORY_RESTAURANT,
            'description' => 'Home style cooking.',
            'phone' => '+959222222222',
            'address' => '45 Market Street',
            'area_id' => $area->id,
            'latitude' => 16.7746,
            'longitude' => 96.1594,
            'rating' => 4.2,
            'price_level' => 2,
            'is_featured' => true,
            'is_active' => true,
        ]);

        $promotion = Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Weekend brunch',
            'description' => 'Two for one.',
            'code' => 'BRUNCH',
            'discount_label' => '2 for 1',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);

        $route = BusRoute::query()->create([
            'line_number' => 'YBS-1',
            'origin' => 'Hlaing',
            'destination' => 'Downtown',
            'position' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.miniapps.index'))->assertOk()->assertSee('Test Kitchen');
        $this->get(route('admin.miniapps.apps'))->assertOk()->assertSee('Shop');
        $this->get(route('admin.miniapps.apps', ['edit' => $app->id, 'q' => 'Shop']))->assertOk();
        $this->get(route('admin.miniapps.businesses'))->assertOk()->assertSee('Test Kitchen');
        $this->get(route('admin.miniapps.businesses', [
            'q' => 'Kitchen',
            'state' => 'active',
            'category' => Business::CATEGORY_RESTAURANT,
            'area' => $area->id,
            'sort' => 'rating',
        ]))->assertOk()->assertSee('Test Kitchen');
        $this->get(route('admin.miniapps.businesses', ['state' => 'deleted']))->assertOk();
        $this->get(route('admin.miniapps.businesses.show', $business))->assertOk()->assertSee('Weekend brunch');
        $this->get(route('admin.miniapps.promotions'))->assertOk()->assertSee('Weekend brunch');
        $this->get(route('admin.miniapps.promotions', ['q' => 'brunch', 'state' => 'active']))->assertOk()->assertSee('Weekend brunch');
        $this->get(route('admin.miniapps.areas'))->assertOk()->assertSee('Downtown');
        $this->get(route('admin.miniapps.areas', ['edit' => $area->id, 'q' => 'Down']))->assertOk();
        $this->get(route('admin.miniapps.bus-routes'))->assertOk()->assertSee('YBS-1');
        $this->get(route('admin.miniapps.bus-routes', ['edit' => $route->id, 'q' => 'YBS']))->assertOk();
        // A server with nothing shipped yet still has to open the desk, because that is
        // the screen an operator looks for when a mini app refuses to download.
        $this->get(route('admin.miniapps.releases'))->assertOk();
        $this->get(route('admin.miniapps.releases', ['slug' => 'shop', 'state' => 'retired']))->assertOk();

        $this->post(route('admin.miniapps.apps.store'), [
            'name' => 'News',
            'description' => 'Local headlines.',
            'icon' => 'news',
            'color' => '#112233',
            'position' => 4,
            'is_active' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('mini_apps', ['slug' => 'news', 'is_active' => 1]);

        $created = MiniApp::query()->where('slug', 'news')->firstOrFail();

        $this->patch(route('admin.miniapps.apps.update', $created), [
            'name' => 'News feed',
            'slug' => 'news',
            'position' => 5,
            'is_active' => 1,
        ])->assertRedirect();
        $this->assertSame('News feed', $created->fresh()->name);

        $this->patch(route('admin.miniapps.apps.toggle', $created))->assertRedirect();
        $this->assertFalse($created->fresh()->is_active);

        $this->delete(route('admin.miniapps.apps.destroy', $created))->assertRedirect();
        $this->assertDatabaseMissing('mini_apps', ['id' => $created->id]);

        $this->post(route('admin.miniapps.businesses.toggle', $business), ['field' => 'active'])->assertRedirect();
        $this->assertFalse($business->fresh()->is_active);

        $this->post(route('admin.miniapps.businesses.toggle', $business), ['field' => 'featured'])->assertRedirect();
        $this->assertFalse($business->fresh()->is_featured);

        $this->patch(route('admin.miniapps.promotions.toggle', $promotion))->assertRedirect();
        $this->assertFalse($promotion->fresh()->is_active);

        $this->post(route('admin.miniapps.areas.store'), [
            'name' => 'Hlaing',
            'city' => 'Yangon',
            'latitude' => 16.8500,
            'longitude' => 96.1200,
            'position' => 1,
            'is_active' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('areas', ['slug' => 'hlaing']);

        $newArea = Area::query()->where('slug', 'hlaing')->firstOrFail();

        $this->patch(route('admin.miniapps.areas.update', $newArea), [
            'name' => 'Hlaing Township',
            'slug' => 'hlaing',
            'city' => 'Yangon',
            'latitude' => 16.8500,
            'longitude' => 96.1200,
            'position' => 2,
            'is_active' => 1,
        ])->assertRedirect();
        $this->assertSame('Hlaing Township', $newArea->fresh()->name);

        $this->patch(route('admin.miniapps.areas.toggle', $newArea))->assertRedirect();
        $this->assertFalse($newArea->fresh()->is_active);

        $this->delete(route('admin.miniapps.areas.destroy', $newArea))->assertRedirect();
        $this->assertDatabaseMissing('areas', ['id' => $newArea->id]);

        $this->post(route('admin.miniapps.bus-routes.store'), [
            'line_number' => 'YBS-2',
            'origin' => 'Insein',
            'destination' => 'Sule',
            'position' => 1,
            'is_active' => 1,
        ])->assertRedirect();

        $newRoute = BusRoute::query()->where('line_number', 'YBS-2')->firstOrFail();

        $this->patch(route('admin.miniapps.bus-routes.update', $newRoute), [
            'line_number' => 'YBS-2',
            'origin' => 'Insein',
            'destination' => 'Sule',
            'position' => 3,
            'is_active' => 1,
        ])->assertRedirect();

        $this->patch(route('admin.miniapps.bus-routes.toggle', $newRoute))->assertRedirect();
        $this->assertFalse($newRoute->fresh()->is_active);

        $this->delete(route('admin.miniapps.bus-routes.destroy', $newRoute))->assertRedirect();
        $this->assertDatabaseMissing('bus_routes', ['id' => $newRoute->id]);

        $this->delete(route('admin.miniapps.promotions.destroy', $promotion))->assertRedirect();
        $this->assertDatabaseMissing('promotions', ['id' => $promotion->id]);

        $this->delete(route('admin.miniapps.businesses.destroy', $business))->assertRedirect();
        $this->assertSoftDeleted('businesses', ['id' => $business->id]);

        $this->post(route('admin.miniapps.businesses.restore', $business->id))->assertRedirect();
        $this->assertNotSoftDeleted('businesses', ['id' => $business->id]);
    }

    public function test_mini_apps_can_be_reordered(): void
    {
        $admin = User::factory()->admin()->create();

        $first = MiniApp::query()->create([
            'slug' => 'first', 'name' => 'First', 'icon' => 'apps', 'color' => '#3390EC', 'position' => 0, 'is_active' => true,
        ]);
        $second = MiniApp::query()->create([
            'slug' => 'second', 'name' => 'Second', 'icon' => 'apps', 'color' => '#3390EC', 'position' => 1, 'is_active' => true,
        ]);
        $third = MiniApp::query()->create([
            'slug' => 'third', 'name' => 'Third', 'icon' => 'apps', 'color' => '#3390EC', 'position' => 2, 'is_active' => true,
        ]);

        $this->actingAs($admin);

        $this->patch(route('admin.miniapps.apps.move', $second), ['direction' => 'up'])->assertRedirect();
        $this->assertSame(0, $second->fresh()->position);
        $this->assertSame(1, $first->fresh()->position);

        $this->patch(route('admin.miniapps.apps.move', $second), ['direction' => 'down'])->assertRedirect();
        $this->assertSame(1, $second->fresh()->position);
        $this->assertSame(0, $first->fresh()->position);

        $this->patch(route('admin.miniapps.apps.move', $third), ['direction' => 'down'])->assertRedirect();
        $this->assertSame(2, $third->fresh()->position);

        $this->patch(route('admin.miniapps.apps.move', $first), ['direction' => 'sideways'])->assertSessionHasErrors('direction');
    }
}
