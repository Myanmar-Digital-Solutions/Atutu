<?php

namespace Tests\Feature;

use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketMerchantUser;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class MerchantPortalTest extends TestCase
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

    private function offer(MarketMerchant $merchant, array $overrides = []): MarketOffer
    {
        return MarketOffer::query()->create(array_merge([
            'merchant_id' => $merchant->id,
            'title' => '20% off dinner',
            'slug' => 'dinner-'.Str::lower(Str::random(6)),
            'discount_type' => MarketOffer::DISCOUNT_PERCENT,
            'discount_value' => 20,
            'min_spend' => 5000,
            'redemption_method' => MarketOffer::METHOD_QR,
            'per_member_limit' => 1,
            'requires_membership' => true,
            'min_tier_rank' => 0,
            'status' => MarketOffer::STATUS_PUBLISHED,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'published_at' => now(),
        ], $overrides));
    }

    public function test_guests_are_redirected_to_the_merchant_login(): void
    {
        $this->get('/merchant')->assertRedirect(route('merchant.login'));
        $this->get('/merchant/login')->assertOk()->assertSee('Sign in to Atutu Business Suite');
    }

    public function test_non_merchant_accounts_cannot_open_the_dashboard(): void
    {
        $user = self::user();

        $this->actingAs($user)->get('/merchant')->assertForbidden();

        $this->post('/merchant/login', [
            'email' => $user->email,
            'password' => 'secret-pass',
        ])->assertSessionHasErrors('email');

        $this->get('/merchant')->assertForbidden();
    }

    public function test_wrong_password_is_rejected(): void
    {
        $owner = self::user();
        $this->merchant($owner);

        $this->post('/merchant/login', [
            'email' => $owner->email,
            'password' => 'wrong-pass',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_owner_can_log_in_and_see_dashboard_data(): void
    {
        $owner = self::user();
        $merchant = $this->merchant($owner);
        $offer = $this->offer($merchant);

        MarketLocation::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'Golden Spoon — Main',
            'address' => 'No. 21, Pansodan Street',
            'city' => 'Yangon',
            'is_primary' => true,
            'status' => MarketLocation::STATUS_ACTIVE,
        ]);

        MarketRedemption::query()->create([
            'reference' => 'MPR-'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create()->id,
            'merchant_id' => $merchant->id,
            'offer_id' => $offer->id,
            'tier_key' => 'gold',
            'tier_name' => 'Gold',
            'status' => MarketRedemption::STATUS_COMPLETED,
            'bill_amount' => 20000,
            'discount_amount' => 4000,
            'final_amount' => 16000,
            'currency' => 'ATT',
            'token_hash' => hash('sha256', Str::random(24)),
            'expires_at' => now()->addHour(),
            'completed_at' => now(),
        ]);

        $this->post('/merchant/login', [
            'email' => $owner->email,
            'password' => 'secret-pass',
        ])->assertRedirect(route('merchant.dashboard'));

        $this->assertAuthenticatedAs($owner);

        $this->get('/merchant')
            ->assertOk()
            ->assertSee('Golden Spoon')
            ->assertSee('20% off dinner')
            ->assertSee('Golden Spoon — Main');
    }

    public function test_active_staff_can_log_in(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant($owner);
        $staff = self::user();

        MarketMerchantUser::query()->create([
            'merchant_id' => $merchant->id,
            'user_id' => $staff->id,
            'role' => MarketMerchantUser::ROLE_MANAGER,
            'is_active' => true,
        ]);

        $this->post('/merchant/login', [
            'email' => $staff->email,
            'password' => 'secret-pass',
        ])->assertRedirect(route('merchant.dashboard'));

        $this->assertAuthenticatedAs($staff);
    }

    public function test_inactive_staff_is_rejected(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant($owner);
        $staff = self::user();

        MarketMerchantUser::query()->create([
            'merchant_id' => $merchant->id,
            'user_id' => $staff->id,
            'role' => MarketMerchantUser::ROLE_STAFF,
            'is_active' => false,
        ]);

        $this->post('/merchant/login', [
            'email' => $staff->email,
            'password' => 'secret-pass',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_banned_merchant_owner_is_rejected(): void
    {
        $owner = User::factory()->banned()->create([
            'email' => 'banned-merchant@example.com',
            'password' => Hash::make('secret-pass'),
        ]);
        $this->merchant($owner);

        $this->post('/merchant/login', [
            'email' => $owner->email,
            'password' => 'secret-pass',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_merchant_can_log_out(): void
    {
        $owner = User::factory()->create();
        $this->merchant($owner);

        $this->actingAs($owner)
            ->post('/merchant/logout')
            ->assertRedirect(route('merchant.login'));

        $this->assertGuest();
    }
}
