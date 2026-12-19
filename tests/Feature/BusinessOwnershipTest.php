<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Businesses on the directory stop being admin-only rows: a member claims one
 * and then maintains its member-facing profile without reaching any field that
 * belongs to moderation or visibility.
 */
class BusinessOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private function business(array $attributes = []): Business
    {
        return Business::query()->create(array_merge([
            'name' => 'Zephyr Cafe',
            'slug' => 'zephyr-cafe-'.Str::lower(Str::random(6)),
            'category' => Business::CATEGORY_CAFE,
            'description' => 'Original description.',
            'is_active' => true,
        ], $attributes));
    }

    public function test_guests_cannot_claim_or_update_a_business(): void
    {
        $business = $this->business();

        $this->postJson("/api/v1/businesses/{$business->id}/claim")->assertUnauthorized();
        $this->patchJson("/api/v1/businesses/{$business->id}", ['description' => 'Changed'])->assertUnauthorized();
    }

    public function test_a_member_claims_an_unclaimed_business(): void
    {
        $user = User::factory()->create();
        $business = $this->business();
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/businesses/{$business->id}/claim")
            ->assertCreated()
            ->assertJsonPath('data.id', $business->id)
            ->assertJsonPath('data.is_claimed', true);

        $fresh = $business->fresh();

        $this->assertSame($user->id, (int) $fresh->owner_user_id);
        $this->assertNotNull($fresh->claimed_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'business.claimed',
            'subject_id' => $business->id,
        ]);

        // Claiming your own business again is harmless and keeps the same owner.
        $this->postJson("/api/v1/businesses/{$business->id}/claim")
            ->assertOk()
            ->assertJsonPath('data.is_claimed', true);
    }

    public function test_another_member_cannot_claim_an_already_claimed_business(): void
    {
        $owner = User::factory()->create();
        $business = $this->business();
        Sanctum::actingAs($owner);
        $this->postJson("/api/v1/businesses/{$business->id}/claim")->assertCreated();

        $intruder = User::factory()->create();
        Sanctum::actingAs($intruder);

        $response = $this->postJson("/api/v1/businesses/{$business->id}/claim")->assertStatus(422);

        $this->assertNotEmpty($response->json('error.details.business'));
        $this->assertSame($owner->id, (int) $business->fresh()->owner_user_id);
    }

    public function test_an_inactive_or_missing_business_cannot_be_claimed(): void
    {
        $hidden = $this->business(['is_active' => false]);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/v1/businesses/{$hidden->id}/claim")->assertNotFound();
        $this->postJson('/api/v1/businesses/999999/claim')->assertNotFound();
    }

    public function test_the_owner_updates_profile_fields_without_touching_admin_fields(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $business = $this->business();
        Sanctum::actingAs($owner);
        $this->postJson("/api/v1/businesses/{$business->id}/claim")->assertCreated();

        $originalSlug = $business->slug;

        $this->patchJson("/api/v1/businesses/{$business->id}", [
            'name' => 'Zephyr Cafe & Bakery',
            'description' => 'Fresh bakes every morning.',
            'phone' => '09770000010',
            'address' => '14 Pansodan Street',
            'website_url' => 'https://zephyrcafe.example',
            'amenities' => ['wifi', 'parking'],
            'payment_methods' => ['cash', 'kbz_pay'],
            'tags' => ['tea_house'],
            'opening_hours' => ['mon' => '09:00-18:00', 'tue' => ''],
            'photos' => ['https://cdn.example/1.jpg'],
            'price_level' => 2,
            // Admin-owned fields must be ignored, not applied.
            'is_featured' => true,
            'is_active' => false,
            'rating' => 5,
            'slug' => 'hijacked-slug',
            'owner_user_id' => $other->id,
            'source_url' => 'https://osm.example/row/1',
            'last_verified_at' => now()->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.name', 'Zephyr Cafe & Bakery')
            ->assertJsonPath('data.description', 'Fresh bakes every morning.')
            ->assertJsonPath('data.is_featured', false)
            ->assertJsonPath('data.is_claimed', true);

        $fresh = $business->fresh();

        $this->assertSame('Fresh bakes every morning.', $fresh->description);
        $this->assertSame('14 Pansodan Street', $fresh->address);
        $this->assertSame('https://zephyrcafe.example', $fresh->website_url);
        $this->assertSame(['wifi', 'parking'], $fresh->amenities);
        $this->assertSame(['cash', 'kbz_pay'], $fresh->payment_methods);
        $this->assertSame(['tea_house'], $fresh->tags);
        $this->assertSame(['mon' => '09:00-18:00'], $fresh->opening_hours);
        $this->assertSame(['https://cdn.example/1.jpg'], $fresh->photos);
        $this->assertSame(2, $fresh->price_level);

        $this->assertFalse((bool) $fresh->is_featured);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame(0.0, (float) $fresh->rating);
        $this->assertSame($originalSlug, $fresh->slug);
        $this->assertSame($owner->id, (int) $fresh->owner_user_id);
        $this->assertNull($fresh->source_url);
        $this->assertNull($fresh->last_verified_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'business.updated',
            'subject_id' => $business->id,
        ]);
    }

    public function test_only_the_owner_can_update_a_business(): void
    {
        $owner = User::factory()->create();
        $business = $this->business();
        Sanctum::actingAs(User::factory()->create());

        // Unclaimed businesses refuse edits until somebody claims them.
        $this->patchJson("/api/v1/businesses/{$business->id}", ['description' => 'No owner'])->assertForbidden();
        $this->assertSame('Original description.', $business->fresh()->description);

        Sanctum::actingAs($owner);
        $this->postJson("/api/v1/businesses/{$business->id}/claim")->assertCreated();

        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("/api/v1/businesses/{$business->id}", ['description' => 'Not mine'])->assertForbidden();
        $this->assertSame('Original description.', $business->fresh()->description);
    }

    public function test_the_owner_update_checks_subcategory_and_price_range(): void
    {
        $owner = User::factory()->create();
        $business = $this->business();
        Sanctum::actingAs($owner);
        $this->postJson("/api/v1/businesses/{$business->id}/claim")->assertCreated();

        $badSubcategory = $this->patchJson("/api/v1/businesses/{$business->id}", [
            'subcategory' => 'not_a_real_subcategory',
        ])->assertStatus(422);

        $this->assertNotEmpty($badSubcategory->json('error.details.subcategory'));

        $badRange = $this->patchJson("/api/v1/businesses/{$business->id}", [
            'price_range_min' => 12000,
            'price_range_max' => 4000,
        ])->assertStatus(422);

        $this->assertNotEmpty($badRange->json('error.details.price_range_max'));

        $this->patchJson("/api/v1/businesses/{$business->id}", [
            'category' => Business::CATEGORY_RESTAURANT,
            'subcategory' => 'burmese',
            'price_range_min' => 4000,
            'price_range_max' => 12000,
        ])->assertOk();

        $fresh = $business->fresh();

        $this->assertSame(Business::CATEGORY_RESTAURANT, $fresh->category);
        $this->assertSame('burmese', $fresh->subcategory);
        $this->assertSame(4000, (int) $fresh->price_range_min);
        $this->assertSame(12000, (int) $fresh->price_range_max);
    }
}
