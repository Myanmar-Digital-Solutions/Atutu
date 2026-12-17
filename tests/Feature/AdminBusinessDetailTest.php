<?php

namespace Tests\Feature;

use App\Modules\Dining\Models\DiningVenue;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A row imported from the OpenStreetMap snapshot is a name and a pin, nothing else.
 * The business detail screen is where that stub becomes something worth sending a
 * member to, so these cover the editor, the review queue and deleted listings.
 */
class AdminBusinessDetailTest extends TestCase
{
    use RefreshDatabase;

    private function signedInAdmin(): User
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        return $admin;
    }

    private function importedStub(array $attributes = []): Business
    {
        return Business::query()->create(array_merge([
            'name' => 'Hmawbi Air Base',
            'slug' => 'hmawbi-air-base-w489606218',
            'category' => Business::CATEGORY_OTHER,
            'subcategory' => 'other',
            'business_type' => 'government',
            'latitude' => 17.1206027,
            'longitude' => 96.0724564,
            'source_url' => 'https://www.openstreetmap.org/way/489606218',
        ], $attributes));
    }

    public function test_the_detail_page_names_what_a_sparse_import_is_missing(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub();

        $this->get(route('admin.miniapps.businesses.show', $business))
            ->assertOk()
            ->assertSee('Profile completeness')
            ->assertSee('Hmawbi Air Base')
            ->assertSee('Missing:')
            ->assertSee('No address on file')
            ->assertSee('OpenStreetMap');
    }

    public function test_an_admin_fills_the_stub_out_in_one_save(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub();

        $this->patch(route('admin.miniapps.businesses.update', $business), [
            'name' => 'Hmawbi Air Base Museum',
            'slug' => 'hmawbi-air-base-w489606218',
            'category' => Business::CATEGORY_OTHER,
            'subcategory' => 'other',
            'business_type' => 'government',
            'description' => 'Small exhibit of Myanmar Air Force history.',
            'phone' => '09 777 000 111',
            'email' => 'tickets@hmawbi-example.mm',
            'website_url' => 'hmawbi-example.mm',
            'address' => 'Hmawbi Township, Bago Region',
            'landmark' => 'North of the airfield gate',
            'opening_hours' => ['tue' => '09:30-16:00', 'wed' => '09:30-16:00', 'sat' => '24h'],
            'hours_note' => 'Closed on public holidays.',
            'price_level' => '1',
            'currency' => 'MMK',
            'price_range_min' => '1000',
            'price_range_max' => '3000',
            'average_cost' => '2000',
            'payment_methods' => ['cash', 'kbz_pay'],
            'amenities' => ['parking', 'restroom'],
            'languages' => ['burmese', 'english'],
            'tags' => "family\nbudget",
            'highlights' => "Vintage aircraft\nGuided tours",
            'photos' => "https://cdn.example/a.jpg\r\nhttps://cdn.example/b.jpg\r\n\r\n",
            'timezone' => 'Asia/Yangon',
            'rating' => '0',
            'is_active' => '1',
            'is_featured' => '0',
        ])->assertRedirect();

        $errors = session('errors');
        $this->assertNull($errors, $errors === null ? '' : json_encode($errors->getMessages()));

        $business->refresh();

        $this->assertSame('Hmawbi Air Base Museum', $business->name);
        $this->assertSame('tickets@hmawbi-example.mm', $business->email);
        $this->assertSame(['tue' => '09:30-16:00', 'wed' => '09:30-16:00', 'sat' => '24h'], $business->opening_hours);
        $this->assertSame(['cash', 'kbz_pay'], $business->payment_methods);
        $this->assertSame(['family', 'budget'], $business->tags);
        $this->assertSame(['Vintage aircraft', 'Guided tours'], $business->highlights);
        $this->assertSame(['https://cdn.example/a.jpg', 'https://cdn.example/b.jpg'], $business->photos);
        $this->assertSame(1000, $business->price_range_min);
        $this->assertFalse($business->is_featured);
        // The imported attribution stays until somebody unchecks the listing on purpose.
        $this->assertSame('https://www.openstreetmap.org/way/489606218', $business->source_url);
        $this->assertNull($business->last_verified_at);
    }

    public function test_a_blank_field_clears_what_was_there(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub([
            'phone' => '09 111 222',
            'address' => 'Old address',
            'amenities' => ['parking'],
        ]);

        // The edit form always posts every field, so a cleared input arrives as an empty
        // string and a fully deselected checkbox group as an empty array.
        $this->patch(route('admin.miniapps.businesses.update', $business), [
            'name' => 'Hmawbi Air Base',
            'category' => Business::CATEGORY_OTHER,
            'price_level' => '1',
            'currency' => 'MMK',
            'rating' => '0',
            'timezone' => 'Asia/Yangon',
            'is_active' => '1',
            'phone' => '',
            'address' => '',
            'amenities' => [],
        ])->assertRedirect();

        $business->refresh();

        $this->assertNull($business->phone);
        $this->assertNull($business->address);
        $this->assertSame([], $business->amenities);
    }

    public function test_a_subcategory_has_to_belong_to_the_chosen_category(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub();

        $this->patch(route('admin.miniapps.businesses.update', $business), [
            'name' => 'Hmawbi Air Base',
            'category' => Business::CATEGORY_CAFE,
            'subcategory' => 'other',
            'price_level' => '1',
            'currency' => 'MMK',
            'rating' => '0',
            'timezone' => 'Asia/Yangon',
        ])->assertSessionHasErrors('subcategory');

        $this->assertSame(Business::CATEGORY_OTHER, $business->fresh()->category);
    }

    public function test_an_unpublished_dining_venue_cannot_take_bookings(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub();

        $venue = DiningVenue::query()->create([
            'slug' => 'closed-venue',
            'name' => 'Closed venue',
            'cuisine' => 'Burmese',
            'address' => 'No. 1, Test Road',
            'city' => 'Yangon',
            'deposit_amount' => 0,
            'status' => DiningVenue::STATUS_DRAFT,
        ]);

        $this->patch(route('admin.miniapps.businesses.update', $business), [
            'name' => 'Hmawbi Air Base',
            'category' => Business::CATEGORY_OTHER,
            'price_level' => '1',
            'currency' => 'MMK',
            'rating' => '0',
            'timezone' => 'Asia/Yangon',
            'dining_venue_id' => (string) $venue->id,
        ])->assertSessionHasErrors('dining_venue_id');

        $this->assertNull($business->fresh()->dining_venue_id);
    }

    public function test_marking_details_current_stamps_the_verification(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub();

        $this->post(route('admin.miniapps.businesses.verify', $business))->assertRedirect();

        $this->assertNotNull($business->fresh()->last_verified_at);
    }

    public function test_hiding_a_review_pulls_it_out_of_the_member_rating(): void
    {
        $admin = $this->signedInAdmin();

        $business = $this->importedStub(['is_active' => true]);

        $author = User::factory()->create(['name' => 'Thida']);
        $other = User::factory()->create(['name' => 'Min']);

        $loud = BusinessReview::query()->create([
            'business_id' => $business->id,
            'user_id' => $author->id,
            'rating' => 5,
            'comment' => 'Spam link in here',
        ]);
        BusinessReview::query()->create([
            'business_id' => $business->id,
            'user_id' => $other->id,
            'rating' => 3,
            'comment' => 'Quiet and calm.',
        ]);

        // The panel and the member API authenticate on different guards, and acting as
        // one retargets the default, so each hop claims the guard it needs.
        Sanctum::actingAs($author);
        $before = $this->getJson('/api/businesses/'.$business->id.'/reviews')->assertOk()->json();
        $this->assertSame(2, (int) $before['rating_count']);
        $this->assertSame(4.0, (float) $before['average_rating']);

        $this->actingAs($admin, 'web');
        $this->post(route('admin.miniapps.businesses.reviews.moderate', [$business, $loud]), [
            'action' => 'hide',
            'reason' => 'Contains an external link',
        ])->assertRedirect();

        $loud->refresh();
        $this->assertTrue($loud->isHidden());
        $this->assertSame('Contains an external link', $loud->hidden_reason);
        $this->assertSame($admin->id, $loud->hidden_by);

        // The row survives, so the wording that got it pulled is still readable.
        $this->assertDatabaseHas('business_reviews', ['id' => $loud->id, 'is_hidden' => true]);
        $this->assertSame(2, $business->allReviews()->count());
        $this->assertSame(1, $business->reviews()->count());

        Sanctum::actingAs($author);
        $after = $this->getJson('/api/businesses/'.$business->id.'/reviews')->assertOk()->json();
        $this->assertSame(1, (int) $after['rating_count']);
        $this->assertSame(3.0, (float) $after['average_rating']);
        $this->assertSame(0, (int) $after['rating_breakdown'][5]);
        $this->assertSame(1, (int) $after['rating_breakdown'][3]);

        $this->actingAs($admin, 'web');
        $this->post(route('admin.miniapps.businesses.reviews.moderate', [$business, $loud]), [
            'action' => 'restore',
        ])->assertRedirect();

        $this->assertFalse($loud->fresh()->isHidden());
        $this->assertNull($loud->fresh()->hidden_reason);
    }

    public function test_hiding_a_review_without_a_reason_is_refused(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub(['is_active' => true]);

        $review = BusinessReview::query()->create([
            'business_id' => $business->id,
            'user_id' => User::factory()->create()->id,
            'rating' => 1,
        ]);

        $this->post(route('admin.miniapps.businesses.reviews.moderate', [$business, $review]), [
            'action' => 'hide',
        ])->assertSessionHasErrors('reason');

        $this->assertFalse($review->fresh()->isHidden());
    }

    public function test_a_review_of_another_business_cannot_be_moderated_through_this_one(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub(['is_active' => true]);
        $elsewhere = $this->importedStub(['name' => 'Other Place', 'slug' => 'other-place']);

        $review = BusinessReview::query()->create([
            'business_id' => $elsewhere->id,
            'user_id' => User::factory()->create()->id,
            'rating' => 2,
        ]);

        $this->post(route('admin.miniapps.businesses.reviews.moderate', [$business, $review]), [
            'action' => 'hide',
            'reason' => 'Crossed wires',
        ])->assertNotFound();

        $this->assertFalse($review->fresh()->isHidden());
    }

    public function test_a_deleted_listing_still_opens_and_can_be_restored(): void
    {
        $this->signedInAdmin();
        $business = $this->importedStub();
        $business->delete();

        $this->get(route('admin.miniapps.businesses.show', $business))
            ->assertOk()
            ->assertSee('Restore business')
            ->assertSee('Deleted')
            // No editor for a row that is not in the directory.
            ->assertDontSee('Save business');

        $this->post(route('admin.miniapps.businesses.restore', $business))->assertRedirect();

        $this->assertNull($business->fresh()->deleted_at);
    }
}
