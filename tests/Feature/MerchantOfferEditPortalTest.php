<?php

namespace Tests\Feature;

use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Support\MarketOfferImageStorage;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MerchantOfferEditPortalTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'merchant-'.Str::lower(Str::random(8)).'@example.com',
            'password' => Hash::make('secret-pass'),
        ], $attributes));
    }

    private function merchant(User $owner, string $status = MarketMerchant::STATUS_APPROVED): MarketMerchant
    {
        return MarketMerchant::query()->create([
            'owner_user_id' => $owner->id,
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-'.Str::lower(Str::random(5)),
            'status' => $status,
            'verification_status' => MarketMerchant::VERIFICATION_VERIFIED,
            'approved_at' => now(),
        ]);
    }

    private function location(MarketMerchant $merchant): MarketLocation
    {
        return MarketLocation::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'Golden Spoon — Main',
            'address' => 'No. 21, Pansodan Street',
            'city' => 'Yangon',
            'is_primary' => true,
            'status' => MarketLocation::STATUS_ACTIVE,
        ]);
    }

    private function offer(MarketMerchant $merchant, array $overrides = []): MarketOffer
    {
        return MarketOffer::query()->create(array_merge([
            'merchant_id' => $merchant->id,
            'title' => '20% off dinner',
            'slug' => 'dinner-'.Str::lower(Str::random(6)),
            'description' => 'Twenty percent off your dinner bill.',
            'discount_type' => MarketOffer::DISCOUNT_PERCENT,
            'discount_value' => 20,
            'min_spend' => 5000,
            'redemption_method' => MarketOffer::METHOD_QR,
            'per_member_limit' => 1,
            'requires_membership' => true,
            'min_tier_rank' => 0,
            'status' => MarketOffer::STATUS_DRAFT,
        ], $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => '20% off dinner',
            'discount_type' => MarketOffer::DISCOUNT_PERCENT,
            'discount_value' => 20,
            'min_spend' => 5000,
            'redemption_method' => MarketOffer::METHOD_QR,
            'per_member_limit' => 1,
            'requires_membership' => '1',
            'min_tier_rank' => 0,
        ], $overrides);
    }

    public function test_owner_can_open_the_edit_form_with_existing_values(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $location = $this->location($merchant);
        $category = MarketCategory::query()->create([
            'slug' => 'food-dining',
            'name' => 'Food & Dining',
            'position' => 0,
            'is_active' => true,
        ]);
        $offer = $this->offer($merchant, ['category_id' => $category->id]);
        $offer->locations()->attach($location->id);

        $this->actingAs($owner)
            ->get('/merchant/offers/'.$offer->id.'/edit')
            ->assertOk()
            ->assertSee('Edit offer')
            ->assertSee('value="20% off dinner"', false)
            ->assertSee('value="20"', false)
            ->assertSee('Golden Spoon — Main')
            ->assertSee('checked', false);
    }

    public function test_owner_can_update_an_offer(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $location = $this->location($merchant);
        $offer = $this->offer($merchant);

        $this->actingAs($owner)
            ->put('/merchant/offers/'.$offer->id, self::payload([
                'title' => '25% off weekend dinner',
                'discount_value' => 25,
                'location_ids' => [$location->id],
            ]))
            ->assertRedirect(route('merchant.dashboard').'#offers')
            ->assertSessionHas('status');

        $offer->refresh();

        $this->assertSame('25% off weekend dinner', $offer->title);
        $this->assertSame(25, $offer->discount_value);
        $this->assertSame(MarketOffer::STATUS_DRAFT, $offer->status);
        $this->assertTrue($offer->locations()->whereKey($location->id)->exists());
    }

    public function test_editing_a_live_offer_returns_it_to_review(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $offer = $this->offer($merchant, [
            'status' => MarketOffer::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $this->actingAs($owner)
            ->put('/merchant/offers/'.$offer->id, self::payload(['discount_value' => 30]))
            ->assertRedirect(route('merchant.dashboard').'#offers');

        $this->assertSame(MarketOffer::STATUS_PENDING, $offer->refresh()->status);
    }

    public function test_archived_offers_cannot_be_updated(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $offer = $this->offer($merchant, ['status' => MarketOffer::STATUS_ARCHIVED]);

        $this->actingAs($owner)
            ->put('/merchant/offers/'.$offer->id, self::payload(['title' => 'Changed']))
            ->assertSessionHasErrors('offer');

        $this->assertSame('20% off dinner', $offer->refresh()->title);
    }

    public function test_replacing_the_cover_deletes_the_previous_file(): void
    {
        $disk = (string) config('mingalarpar.market.image_disk', 'local');
        Storage::fake($disk);

        $owner = self::user();
        $merchant = $this->merchant($owner);
        $offer = $this->offer($merchant);

        $images = app(MarketOfferImageStorage::class);
        $old = $images->store(UploadedFile::fake()->image('old.jpg', 400, 400), $offer);
        $offer->forceFill(['cover_url' => $old])->save();

        $this->actingAs($owner)
            ->put('/merchant/offers/'.$offer->id, self::payload([
                'cover_image' => UploadedFile::fake()->image('new.jpg', 600, 600),
            ]))
            ->assertRedirect(route('merchant.dashboard').'#offers');

        $new = $offer->refresh()->cover_url;

        $this->assertNotSame($old, $new);
        Storage::disk($disk)->assertMissing($old);
        Storage::disk($disk)->assertExists($new);
    }

    public function test_other_merchants_offer_cannot_be_edited(): void
    {
        $owner = self::user();
        $this->merchant($owner);

        $otherMerchant = $this->merchant(self::user());
        $offer = $this->offer($otherMerchant);

        $this->actingAs($owner)
            ->get('/merchant/offers/'.$offer->id.'/edit')
            ->assertForbidden();

        $this->actingAs($owner)
            ->put('/merchant/offers/'.$offer->id, self::payload(['title' => 'Hijacked']))
            ->assertForbidden();

        $this->assertSame('20% off dinner', $offer->refresh()->title);
    }

    public function test_edit_form_keeps_old_input_after_a_validation_error(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $offer = $this->offer($merchant);

        $this->actingAs($owner)
            ->from('/merchant/offers/'.$offer->id.'/edit')
            ->put('/merchant/offers/'.$offer->id, self::payload([
                'title' => 'Kept title',
                'discount_value' => 200,
            ]))
            ->assertRedirect('/merchant/offers/'.$offer->id.'/edit')
            ->assertSessionHasErrors('discount_value');

        $this->actingAs($owner)
            ->get('/merchant/offers/'.$offer->id.'/edit')
            ->assertSee('value="Kept title"', false);
    }
}
