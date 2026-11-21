<?php

namespace Tests\Feature;

use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MerchantOfferPortalTest extends TestCase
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

    public function test_owner_can_open_the_create_offer_form(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $this->location($merchant);
        MarketCategory::query()->create([
            'slug' => 'food-dining',
            'name' => 'Food & Dining',
            'position' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($owner)
            ->get('/merchant/offers/create')
            ->assertOk()
            ->assertSee('New offer')
            ->assertSee('Food &amp; Dining', false)
            ->assertSee('Golden Spoon — Main');
    }

    public function test_owner_can_create_a_draft_offer(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $location = $this->location($merchant);

        $this->actingAs($owner)
            ->post('/merchant/offers', self::payload([
                'description' => 'Twenty percent off your dinner bill.',
                'location_ids' => [$location->id],
                'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
                'ends_at' => now()->addMonth()->format('Y-m-d\TH:i'),
            ]))
            ->assertRedirect(route('merchant.dashboard').'#offers')
            ->assertSessionHas('status');

        $offer = MarketOffer::query()->firstOrFail();

        $this->assertSame($merchant->id, $offer->merchant_id);
        $this->assertSame('20% off dinner', $offer->title);
        $this->assertSame(MarketOffer::STATUS_DRAFT, $offer->status);
        $this->assertSame(20, $offer->discount_value);
        $this->assertTrue($offer->locations()->whereKey($location->id)->exists());
    }

    public function test_membership_requirement_can_be_turned_off(): void
    {
        $owner = self::user();
        $this->merchant($owner);

        $this->actingAs($owner)
            ->post('/merchant/offers', self::payload(['requires_membership' => '0']))
            ->assertRedirect(route('merchant.dashboard').'#offers');

        $this->assertFalse(MarketOffer::query()->firstOrFail()->requires_membership);
    }

    public function test_percentage_discount_cannot_exceed_100(): void
    {
        $owner = self::user();
        $this->merchant($owner);

        $this->actingAs($owner)
            ->post('/merchant/offers', self::payload(['discount_value' => 150]))
            ->assertSessionHasErrors('discount_value');

        $this->assertSame(0, MarketOffer::query()->count());
    }

    public function test_offer_must_end_after_it_starts(): void
    {
        $owner = self::user();
        $this->merchant($owner);

        $this->actingAs($owner)
            ->post('/merchant/offers', self::payload([
                'starts_at' => now()->addMonth()->format('Y-m-d\TH:i'),
                'ends_at' => now()->addDay()->format('Y-m-d\TH:i'),
            ]))
            ->assertSessionHasErrors('ends_at');

        $this->assertSame(0, MarketOffer::query()->count());
    }

    public function test_unapproved_merchant_cannot_create_offers(): void
    {
        $owner = self::user();
        $this->merchant($owner, MarketMerchant::STATUS_PENDING);

        $this->actingAs($owner)
            ->post('/merchant/offers', self::payload())
            ->assertSessionHasErrors('merchant');

        $this->assertSame(0, MarketOffer::query()->count());
    }

    public function test_non_merchant_cannot_create_offers(): void
    {
        $this->actingAs(self::user())
            ->get('/merchant/offers/create')
            ->assertForbidden();
    }

    public function test_owner_can_submit_a_draft_for_review(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $offer = MarketOffer::query()->create([
            'merchant_id' => $merchant->id,
            'title' => 'Draft deal',
            'slug' => 'draft-deal',
            'discount_type' => MarketOffer::DISCOUNT_PERCENT,
            'discount_value' => 10,
            'min_spend' => 0,
            'redemption_method' => MarketOffer::METHOD_QR,
            'per_member_limit' => 1,
            'requires_membership' => true,
            'min_tier_rank' => 0,
            'status' => MarketOffer::STATUS_DRAFT,
        ]);

        $this->actingAs($owner)
            ->post('/merchant/offers/'.$offer->id.'/submit')
            ->assertRedirect(route('merchant.dashboard').'#offers')
            ->assertSessionHas('status');

        $this->assertSame(MarketOffer::STATUS_PENDING, $offer->refresh()->status);
    }

    public function test_owner_can_upload_a_cover_image_with_the_offer(): void
    {
        $disk = (string) config('mingalarpar.market.image_disk', 'local');
        Storage::fake($disk);

        $owner = self::user();
        $merchant = $this->merchant($owner);

        $this->actingAs($owner)
            ->post('/merchant/offers', self::payload([
                'cover_image' => UploadedFile::fake()->image('cover.jpg', 600, 600),
            ]))
            ->assertRedirect(route('merchant.dashboard').'#offers');

        $offer = MarketOffer::query()->firstOrFail();

        $this->assertNotNull($offer->cover_url);
        $this->assertStringStartsWith(
            'mingalarpar/offers/'.$merchant->id.'/'.$offer->id.'/',
            $offer->cover_url,
        );
        Storage::disk($disk)->assertExists($offer->cover_url);
    }

    public function test_cover_image_must_be_a_supported_image(): void
    {
        $disk = (string) config('mingalarpar.market.image_disk', 'local');
        Storage::fake($disk);

        $owner = self::user();
        $this->merchant($owner);

        $this->actingAs($owner)
            ->post('/merchant/offers', self::payload([
                'cover_image' => UploadedFile::fake()->create('cover.pdf', 100, 'application/pdf'),
            ]))
            ->assertSessionHasErrors('cover_image');

        $this->assertSame(0, MarketOffer::query()->count());
    }

    public function test_other_merchants_offer_cannot_be_submitted(): void
    {
        $owner = self::user();
        $this->merchant($owner);

        $otherMerchant = $this->merchant(self::user());
        $offer = MarketOffer::query()->create([
            'merchant_id' => $otherMerchant->id,
            'title' => 'Not yours',
            'slug' => 'not-yours',
            'discount_type' => MarketOffer::DISCOUNT_PERCENT,
            'discount_value' => 10,
            'min_spend' => 0,
            'redemption_method' => MarketOffer::METHOD_QR,
            'per_member_limit' => 1,
            'requires_membership' => true,
            'min_tier_rank' => 0,
            'status' => MarketOffer::STATUS_DRAFT,
        ]);

        $this->actingAs($owner)
            ->post('/merchant/offers/'.$offer->id.'/submit')
            ->assertForbidden();

        $this->assertSame(MarketOffer::STATUS_DRAFT, $offer->refresh()->status);
    }
}
