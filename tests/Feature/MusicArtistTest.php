<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\MusicRoyaltyEntry;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\MusicRoyaltyService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MusicArtistTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $storedFiles = [];

    protected function tearDown(): void
    {
        Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->delete($this->storedFiles);

        parent::tearDown();
    }

    private function artist(array $attributes = []): Vendor
    {
        $user = User::factory()->create();
        $slug = 'artist-'.Str::lower(Str::random(8));

        $vendor = Vendor::query()->create(array_merge([
            'user_id' => $user->id,
            'name' => 'Htet Nay '.Str::upper(Str::random(3)),
            'slug' => $slug,
            'description' => 'Indie singer-songwriter from Yangon.',
            'phone' => '09123456789',
            'viber' => '09123456789',
            'address' => 'No. 5, Inya Road',
            'city' => 'Yangon',
            'vendor_type' => Vendor::TYPE_ARTIST,
            'artist_genre' => 'Indie',
            'payout_method' => Vendor::PAYOUT_WALLET,
            'status' => Vendor::STATUS_ACTIVE,
            'seller_policy_accepted_at' => now(),
            'application_submitted_at' => now(),
            'approved_at' => now(),
            'accepts_orders' => false,
            'pickup_enabled' => false,
            'delivery_enabled' => false,
        ], $attributes));

        return $vendor->setRelation('user', $user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function track(Vendor $artist, array $attributes = []): Product
    {
        $disk = Storage::disk((string) config('atutu.shop.digital_disk', 'local'));
        $digitalPath = 'shop-digital/tests/'.uniqid().'.mp3';
        $previewPath = 'shop-previews/tests/'.uniqid().'.mp3';
        $disk->put($digitalPath, 'full-track-payload');
        $disk->put($previewPath, 'preview-payload');
        $this->storedFiles[] = $digitalPath;
        $this->storedFiles[] = $previewPath;

        return Product::query()->create(array_merge([
            'vendor_id' => $artist->id,
            'name' => 'Mandalay Nights',
            'slug' => 'track-'.uniqid(),
            'sku' => 'MUS-'.uniqid(),
            'product_type' => Product::TYPE_MUSIC,
            'description' => 'Debut single.',
            'price' => 3000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'digital_path' => $digitalPath,
            'digital_file_name' => 'mandalay-nights.mp3',
            'digital_mime' => 'audio/mpeg',
            'digital_size' => 18,
            'duration_seconds' => 185,
            'preview_path' => $previewPath,
            'preview_mime' => 'audio/mpeg',
            'preview_size' => 15,
            'album_title' => 'Yangon Tape',
            'track_number' => 1,
            'release_date' => '2026-11-01',
            'is_active' => true,
        ], $attributes));
    }

    private function fundWallet(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP, null, 'Test top-up');
    }

    private function grantOwnership(User $user, Product $product): void
    {
        $order = Order::query()->create([
            'user_id' => $user->id,
            'number' => 'TST-'.Str::upper(Str::random(10)),
            'status' => Order::STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_PAID,
            'fulfillment_type' => Order::FULFILLMENT_PICKUP,
            'subtotal' => (int) $product->price,
            'shipping_fee' => 0,
            'discount_total' => 0,
            'total' => (int) $product->price,
            'currency' => 'ATT',
            'placed_at' => now(),
            'paid_at' => now(),
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_type' => $product->product_type,
            'vendor_id' => $product->vendor_id,
            'name' => $product->name,
            'unit_price' => (int) $product->price,
            'quantity' => 1,
            'line_total' => (int) $product->price,
            'commission_amount' => 0,
            'vendor_amount' => (int) $product->price,
        ]);
    }

    private function fundPlatform(int $amount): void
    {
        $wallets = app(WalletService::class);
        $wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE)
            ->forceFill(['balance' => $amount])
            ->save();
    }

    public function test_member_can_apply_to_an_auto_approved_artist_studio(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/artist/apply', [
            'name' => 'Lwin Moe',
            'artist_genre' => 'Folk',
            'description' => 'Acoustic storyteller.',
            'phone' => '09111222333',
            'city' => 'Mandalay',
            'seller_policy' => '1',
        ])->assertCreated()
            ->assertJsonPath('data.artist.is_artist', true)
            ->assertJsonPath('data.artist.status', Vendor::STATUS_ACTIVE)
            ->assertJsonPath('data.artist.artist_genre', 'Folk');

        $this->assertSame($response->json('config.registration_fee'), 0);
        $this->assertDatabaseHas('vendors', [
            'user_id' => $user->id,
            'vendor_type' => Vendor::TYPE_ARTIST,
            'status' => Vendor::STATUS_ACTIVE,
        ]);

        $this->getJson('/api/artist/studio')
            ->assertOk()
            ->assertJsonPath('data.artist.id', $response->json('data.artist.id'))
            ->assertJsonPath('data.totals.tracks', 0);
    }

    public function test_existing_shop_seller_cannot_reapply_but_can_open_the_studio(): void
    {
        $user = User::factory()->create();
        $shop = Vendor::query()->create([
            'user_id' => $user->id,
            'name' => 'Inya Groceries',
            'slug' => 'inya-groceries-'.Str::lower(Str::random(5)),
            'phone' => '09123456789',
            'city' => 'Yangon',
            'vendor_type' => Vendor::TYPE_SHOP,
            'status' => Vendor::STATUS_ACTIVE,
            'seller_policy_accepted_at' => now(),
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/artist/apply', [
            'name' => 'Inya Groceries',
            'phone' => '09123456789',
            'city' => 'Yangon',
            'seller_policy' => '1',
        ])->assertStatus(409);

        $this->getJson('/api/artist/studio')
            ->assertOk()
            ->assertJsonPath('data.artist.id', $shop->id)
            ->assertJsonPath('data.artist.is_artist', false);
    }

    public function test_vendor_can_publish_a_track_with_album_metadata_and_preview(): void
    {
        $artist = $this->artist();
        Sanctum::actingAs($artist->user);

        $created = $this->postJson('/api/vendor/products', [
            'name' => 'Golden Hour',
            'price' => 3500,
            'product_type' => 'music',
            'album_title' => 'Golden Hour EP',
            'track_number' => 2,
            'release_date' => '2026-11-20',
            'is_active' => false,
        ])->assertCreated()->json();

        $this->post('/api/vendor/products/'.$created['id'].'/file', [
            'file' => UploadedFile::fake()->create('golden-hour.mp3', 128, 'audio/mpeg'),
            'duration_seconds' => 201,
        ], ['Accept' => 'application/json'])->assertOk();

        $this->post('/api/vendor/products/'.$created['id'].'/preview', [
            'preview' => UploadedFile::fake()->create('golden-hour-clip.mp3', 64, 'audio/mpeg'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->patchJson('/api/vendor/products/'.$created['id'], [
            'name' => 'Golden Hour',
            'price' => 3500,
            'product_type' => 'music',
            'album_title' => 'Golden Hour EP',
            'track_number' => 2,
            'release_date' => '2026-11-20',
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('album_title', 'Golden Hour EP')
            ->assertJsonPath('track_number', 2)
            ->assertJsonPath('is_active', true);

        $stored = Product::query()->findOrFail($created['id']);
        $this->storedFiles[] = $stored->digital_path;
        $this->storedFiles[] = $stored->preview_path;

        $page = $this->getJson('/api/shop/music/artists/'.$artist->id)
            ->assertOk()
            ->assertJsonPath('data.albums.0.title', 'Golden Hour EP')
            ->assertJsonPath('data.albums.0.track_count', 1)
            ->assertJsonPath('data.artist.tracks_count', 1)
            ->json();

        $this->assertNotNull($page['data']['albums'][0]['tracks'][0]['preview_url']);
        $this->assertSame('music', $page['data']['albums'][0]['tracks'][0]['type']);
    }

    public function test_preview_plays_count_but_do_not_earn_royalties(): void
    {
        $artist = $this->artist();
        $track = $this->track($artist);
        $fan = User::factory()->create();
        Sanctum::actingAs($fan);

        $this->postJson('/api/shop/products/'.$track->id.'/plays', ['kind' => 'preview'])
            ->assertOk()
            ->assertJsonPath('play_count', 1)
            ->assertJsonPath('full_play_count', 0)
            ->assertJsonPath('royalty_eligible', false);

        $this->assertDatabaseCount('music_royalty_entries', 0);

        $withoutPreview = $this->track($artist, ['preview_path' => null]);

        $this->postJson('/api/shop/products/'.$withoutPreview->id.'/plays', ['kind' => 'preview'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('kind');
    }

    public function test_full_play_requires_ownership_and_pays_one_royalty_per_day(): void
    {
        $artist = $this->artist();
        $track = $this->track($artist);
        $fan = User::factory()->create();
        $this->grantOwnership($fan, $track);
        $this->fundPlatform(1000);

        Sanctum::actingAs($fan);

        $this->postJson('/api/shop/products/'.$track->id.'/plays', ['kind' => 'full'])
            ->assertOk()
            ->assertJsonPath('play_count', 1)
            ->assertJsonPath('full_play_count', 1)
            ->assertJsonPath('royalty_eligible', true);

        $this->assertSame(1, MusicRoyaltyEntry::query()->count());
        $entry = MusicRoyaltyEntry::query()->firstOrFail();
        $this->assertSame(MusicRoyaltyEntry::STATUS_PAID, $entry->status);
        $this->assertSame(5, (int) $entry->amount);

        $this->postJson('/api/shop/products/'.$track->id.'/plays', ['kind' => 'full'])
            ->assertOk()
            ->assertJsonPath('full_play_count', 2);

        $this->assertSame(1, MusicRoyaltyEntry::query()->count());

        $artistBalance = (int) app(WalletService::class)->summary($artist->user->fresh())['balance'];
        $this->assertSame(5, $artistBalance);

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/shop/products/'.$track->id.'/plays', ['kind' => 'full'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('track');
    }

    public function test_royalty_stays_pending_until_platform_revenue_is_available(): void
    {
        $artist = $this->artist();
        $track = $this->track($artist);
        $fan = User::factory()->create();
        $this->grantOwnership($fan, $track);

        Sanctum::actingAs($fan);
        $this->postJson('/api/shop/products/'.$track->id.'/plays', ['kind' => 'full'])->assertOk();

        $entry = MusicRoyaltyEntry::query()->firstOrFail();
        $this->assertSame(MusicRoyaltyEntry::STATUS_PENDING, $entry->status);
        $this->assertSame(0, (int) app(WalletService::class)->summary($artist->user->fresh())['balance']);

        $this->fundPlatform(500);
        $this->assertSame(1, app(MusicRoyaltyService::class)->payoutPending());

        $entry->refresh();
        $this->assertSame(MusicRoyaltyEntry::STATUS_PAID, $entry->status);
        $this->assertSame(5, (int) app(WalletService::class)->summary($artist->user->fresh())['balance']);
    }

    public function test_fan_tip_moves_net_amount_to_artist_and_fee_to_platform(): void
    {
        $artist = $this->artist();
        $track = $this->track($artist);
        $fan = User::factory()->create();
        $this->fundWallet($fan, 20000);

        Sanctum::actingAs($fan);

        $this->postJson('/api/shop/music/artists/'.$artist->id.'/tip', [
            'amount' => 2000,
            'message' => 'Love this track!',
            'product_id' => $track->id,
        ])->assertCreated()
            ->assertJsonPath('data.amount', 2000)
            ->assertJsonPath('data.fee', 100)
            ->assertJsonPath('data.net_amount', 1900);

        $wallets = app(WalletService::class);
        $this->assertSame(18000, (int) $wallets->summary($fan->fresh())['balance']);
        $this->assertSame(1900, (int) $wallets->summary($artist->user->fresh())['balance']);
        $this->assertSame(100, (int) $wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->fresh()->balance);

        $this->assertDatabaseHas('music_tips', [
            'vendor_id' => $artist->id,
            'user_id' => $fan->id,
            'product_id' => $track->id,
            'amount' => 2000,
            'fee' => 100,
            'net_amount' => 1900,
        ]);

        $this->postJson('/api/shop/music/artists/'.$artist->id.'/tip', ['amount' => 100])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        Sanctum::actingAs($artist->user);

        $this->postJson('/api/shop/music/artists/'.$artist->id.'/tip', ['amount' => 1000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');
    }

    public function test_artist_page_marks_owner_and_tracks_followers(): void
    {
        $artist = $this->artist();
        $track = $this->track($artist);
        $fan = User::factory()->create();

        Sanctum::actingAs($fan);

        $this->getJson('/api/shop/music/artists/'.$artist->id)
            ->assertOk()
            ->assertJsonPath('data.artist.is_owner', false)
            ->assertJsonPath('data.artist.is_following', false);

        $this->postJson('/api/shop/vendors/'.$artist->id.'/follow')
            ->assertCreated()
            ->assertJsonPath('following', true)
            ->assertJsonPath('followers_count', 1);

        $this->getJson('/api/shop/music/artists/'.$artist->id)
            ->assertOk()
            ->assertJsonPath('data.artist.is_following', true)
            ->assertJsonPath('data.artist.followers_count', 1)
            ->assertJsonPath('data.artist.total_plays', 0);

        Sanctum::actingAs($artist->user);

        $this->getJson('/api/shop/music/artists/'.$artist->id)
            ->assertOk()
            ->assertJsonPath('data.artist.is_owner', true);

        Sanctum::actingAs($fan);
        $this->deleteJson('/api/shop/vendors/'.$artist->id.'/follow')
            ->assertOk()
            ->assertJsonPath('following', false)
            ->assertJsonPath('followers_count', 0);

        $this->assertSame(0, (int) $track->fresh()->play_count);
    }
}
