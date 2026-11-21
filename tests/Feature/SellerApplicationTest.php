<?php

namespace Tests\Feature;

use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SellerApplicationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function applicationPayload(array $attributes = []): array
    {
        return array_merge([
            'name' => 'Aung Handmade',
            'phone' => '09123456789',
            'viber' => '09123456789',
            'facebook' => 'https://facebook.com/aunghandmade',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'nrc_number' => '12/ABC(N)123456',
            'seller_policy' => '1',
            'nrc' => UploadedFile::fake()->image('nrc.jpg', 800, 600),
        ], $attributes);
    }

    private function fundWallet(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $methodId = (int) $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $methodId,
        ])->assertCreated();
    }

    private function apply(User $user, int $balance = 30000, array $attributes = []): Vendor
    {
        $this->fundWallet($user, $balance);

        Sanctum::actingAs($user);

        $id = (int) $this->post('/api/vendor', $this->applicationPayload($attributes), [
            'Accept' => 'application/json',
        ])
            ->assertCreated()
            ->json('data.id');

        return Vendor::query()->findOrFail($id);
    }

    public function test_application_requires_contact_details_nrc_and_policy(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $payload = $this->applicationPayload();
        unset($payload['viber'], $payload['address'], $payload['city'], $payload['nrc_number'], $payload['nrc'], $payload['seller_policy']);

        $this->post('/api/vendor', $payload, ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'viber',
                'address',
                'city',
                'nrc_number',
                'nrc',
                'seller_policy',
            ]);

        // Every other requirement can be met, but a shop still needs one
        // channel customers can reach it on.
        $this->post('/api/vendor', $this->applicationPayload(['facebook' => '']), [
            'Accept' => 'application/json',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['facebook']);

        $this->assertSame(0, Vendor::query()->count());
    }

    public function test_application_is_rejected_when_the_wallet_cannot_cover_the_fee(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $this->fundWallet($user, 5000);

        Sanctum::actingAs($user);

        $this->post('/api/vendor', $this->applicationPayload(), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['wallet']);

        $this->assertSame(0, Vendor::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('seller-nrc'));
        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
    }

    public function test_lifetime_fee_is_charged_once_and_the_shop_waits_for_review(): void
    {
        Storage::fake('local');

        $seller = User::factory()->create();
        $shop = $this->apply($seller);

        $this->assertSame(Vendor::STATUS_PENDING, $shop->status);
        $this->assertNotNull($shop->application_submitted_at);
        $this->assertNotNull($shop->seller_policy_accepted_at);
        $this->assertTrue($shop->hasPaidRegistrationFee());
        $this->assertSame(30000, (int) $shop->registration_fee);
        $this->assertNotNull($shop->registration_payment_id);
        $this->assertSame(0, (int) Wallet::query()->where('user_id', $seller->id)->value('balance'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $seller->id,
            'reason' => WalletTransaction::REASON_SELLER_REGISTRATION,
            'amount' => 30000,
        ]);

        $this->assertDatabaseHas('payments', [
            'user_id' => $seller->id,
            'gateway' => 'wallet',
            'amount' => 30000,
            'status' => 'succeeded',
        ]);

        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $seller->id)
            ->where('reason', WalletTransaction::REASON_SELLER_REGISTRATION)
            ->count());

        // A pending shop cannot list products yet.
        $this->postJson('/api/vendor/products', [
            'name' => 'Lacquer Bowl',
            'price' => 2000,
            'stock_quantity' => 10,
        ])->assertForbidden();

        // The shop is not visible in the marketplace before approval.
        $this->getJson('/api/shop/vendors/'.$shop->slug)->assertNotFound();
    }

    public function test_admin_approval_activates_the_shop_and_notifies_the_seller(): void
    {
        Storage::fake('local');

        $seller = User::factory()->create();
        $shop = $this->apply($seller);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->post(route('admin.vendors.approve', $shop))->assertRedirect();

        $shop->refresh();
        $this->assertSame(Vendor::STATUS_ACTIVE, $shop->status);
        $this->assertNotNull($shop->approved_at);
        $this->assertTrue(UserNotification::query()
            ->where('user_id', $seller->id)
            ->where('type', 'vendor.approved')
            ->exists());

        Sanctum::actingAs($seller);

        $this->postJson('/api/vendor/products', [
            'name' => 'Lacquer Bowl',
            'price' => 2000,
            'stock_quantity' => 10,
        ])->assertCreated();
    }

    public function test_rejected_seller_can_fix_details_and_resubmit_without_paying_again(): void
    {
        Storage::fake('local');

        $seller = User::factory()->create();
        $shop = $this->apply($seller);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->post(route('admin.vendors.reject', $shop), [
            'application_note' => 'The NRC photo is blurry.',
        ])->assertRedirect();

        $shop->refresh();
        $this->assertSame(Vendor::STATUS_REJECTED, $shop->status);
        $this->assertSame('The NRC photo is blurry.', $shop->application_note);
        $this->assertNotNull($shop->rejected_at);

        Sanctum::actingAs($seller);

        $this->getJson('/api/vendor')
            ->assertOk()
            ->assertJsonPath('data.status', Vendor::STATUS_REJECTED)
            ->assertJsonPath('data.application.note', 'The NRC photo is blurry.');

        $this->post('/api/vendor/nrc', [
            'nrc' => UploadedFile::fake()->image('nrc-retake.jpg', 1200, 900),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->patchJson('/api/vendor', [
            'name' => $shop->name,
            'viber' => '09987654321',
            'resubmit' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', Vendor::STATUS_PENDING);

        $shop->refresh();
        $this->assertSame(Vendor::STATUS_PENDING, $shop->status);
        $this->assertNull($shop->rejected_at);
        $this->assertNull($shop->application_note);
        $this->assertSame('09987654321', $shop->viber);

        // Resubmission never charges the lifetime fee twice.
        $this->assertSame(0, (int) Wallet::query()->where('user_id', $seller->id)->value('balance'));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $seller->id)
            ->where('reason', WalletTransaction::REASON_SELLER_REGISTRATION)
            ->count());
    }

    public function test_social_links_are_normalized_and_identity_documents_stay_private(): void
    {
        Storage::fake('local');

        $seller = User::factory()->create();
        $shop = $this->apply($seller, 30000, [
            'facebook' => 'facebook.com/aunghandmade',
            'telegram' => '@aunghandmade',
        ]);

        $this->assertSame('https://facebook.com/aunghandmade', $shop->facebook);

        Sanctum::actingAs($seller);

        $this->getJson('/api/vendor')
            ->assertOk()
            ->assertJsonPath('data.facebook', 'https://facebook.com/aunghandmade')
            ->assertJsonPath('data.telegram', '@aunghandmade')
            ->assertJsonPath('data.nrc.number', '12/ABC(N)123456')
            ->assertJsonPath('data.nrc.has_image', true)
            ->assertJsonPath('data.application.status', Vendor::STATUS_PENDING)
            ->assertJsonPath('data.registration.fee', 30000);

        // Customers see the shop's public contact channels, never the NRC or
        // the application review trail.
        $shop->forceFill(['status' => Vendor::STATUS_ACTIVE])->save();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/shop/vendors/'.$shop->slug)
            ->assertOk()
            ->assertJsonPath('data.facebook', 'https://facebook.com/aunghandmade')
            ->assertJsonPath('data.viber', '09123456789')
            ->assertJsonMissingPath('data.nrc')
            ->assertJsonMissingPath('data.application')
            ->assertJsonMissingPath('data.registration');
    }

    public function test_seller_can_update_and_remove_the_private_nrc_photo(): void
    {
        Storage::fake('local');

        $seller = User::factory()->create();
        $shop = $this->apply($seller);

        $stored = Storage::disk('local')->allFiles('seller-nrc/'.$seller->id);
        $this->assertCount(1, $stored);

        Sanctum::actingAs($seller);

        $this->post('/api/vendor/nrc', [
            'nrc' => UploadedFile::fake()->image('nrc-new.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.nrc.has_image', true);

        $this->assertCount(1, Storage::disk('local')->allFiles('seller-nrc/'.$seller->id));

        $this->deleteJson('/api/vendor/nrc')
            ->assertOk()
            ->assertJsonPath('data.nrc.has_image', false);

        $shop->refresh();
        $this->assertNull($shop->nrc_image_path);
        $this->assertSame([], Storage::disk('local')->allFiles('seller-nrc/'.$seller->id));
    }
}
