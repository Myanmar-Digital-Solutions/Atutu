<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ResellerEarning;
use App\Modules\Shop\Models\ResellerLink;
use App\Modules\Shop\Models\ResellerProgram;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ResellerService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The reseller money path: a share link carved out of the shop's own payout at
 * checkout, settled, held when it passes the cap and taken back when the order
 * dies. The buyer's total never moves — only who receives it.
 */
class ResellerCommissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['atutu.shop.reseller.require_approval' => false]);
    }

    private function shop(User $owner, int $commission = 0): Vendor
    {
        return Vendor::query()->create([
            'user_id' => $owner->id,
            'name' => 'Lettaphet Tea',
            'slug' => 'lettaphet-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => $commission,
        ]);
    }

    private function product(Vendor $vendor, int $price = 10000): Product
    {
        return Product::query()->create([
            'vendor_id' => $vendor->id,
            'name' => 'Pickup Tea Set',
            'slug' => 'pickup-tea-'.uniqid(),
            'sku' => 'TEA-'.uniqid(),
            'product_type' => Product::TYPE_PHYSICAL,
            'price' => $price,
            'currency' => 'ATT',
            'track_stock' => false,
            'is_active' => true,
        ]);
    }

    private function fundedUser(int $balance = 100000): User
    {
        $user = User::factory()->create();

        if ($balance > 0) {
            app(WalletService::class)->credit(
                $user,
                $balance,
                WalletTransaction::REASON_TOPUP,
                null,
                'Opening float',
            );
        }

        return $user;
    }

    private function balance(User $user): int
    {
        return (int) app(WalletService::class)->wallet($user)->balance;
    }

    /**
     * @return array{0: Order, 1: OrderItem}
     */
    private function checkout(User $buyer, Product $product, ?string $token = null): array
    {
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/shop/cart', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk();

        $this->postJson('/api/v1/orders', [
            'fulfillment_type' => 'pickup',
            'use_wallet' => true,
            'reseller_token' => $token,
        ])->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();

        return [$order, $order->items()->firstOrFail()];
    }

    private function open(ResellerProgram|Vendor $vendor, Product $product, int $bps = 1000): ResellerProgram
    {
        $service = app(ResellerService::class);

        return $vendor instanceof ResellerProgram
            ? $vendor
            : $service->open($vendor, $product, $vendor->user ?? User::query()->findOrFail($vendor->user_id), $bps, 'Share our tea');
    }

    public function test_a_share_link_carves_its_commission_out_of_the_shop_payout(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->fundedUser(20000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);

        $link = app(ResellerService::class)->join($program, $reseller);

        $this->assertStringContainsString($link->uuid, $link->shareUrl());

        [$order, $item] = $this->checkout($buyer, $product, $link->uuid);

        $this->assertSame(10000, (int) $item->line_total);
        $this->assertSame(0, (int) $item->commission_amount);
        $this->assertSame(9000, (int) $item->vendor_amount);
        $this->assertSame(1000, (int) $item->reseller_amount);
        $this->assertSame(1000, (int) $item->reseller_bps);
        $this->assertSame($link->id, (int) $item->reseller_link_id);
        $this->assertSame(10000, (int) $order->total);

        $this->assertSame(9000, $this->balance($owner));
        $this->assertSame(1000, $this->balance($reseller));
        $this->assertSame(19000, $this->balance($buyer));

        $earning = ResellerEarning::query()->where('order_item_id', $item->id)->firstOrFail();

        $this->assertSame(ResellerEarning::STATUS_PAID, $earning->status);
        $this->assertSame($link->id, $earning->reseller_link_id);
        $this->assertNotNull($earning->wallet_transaction_id);
        $this->assertSame(1000, (int) $earning->amount);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $reseller->id,
            'reason' => WalletTransaction::REASON_RESELLER_EARNING,
            'amount' => 1000,
        ]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reseller->id,
            'type' => 'reseller.earning',
        ]);

        $this->assertSame(1, $program->refresh()->sales_count);
        $this->assertSame(1000, (int) $program->refresh()->paid_total);
        $this->assertSame(1, $link->refresh()->sales_count);
    }

    public function test_settlement_twice_pays_the_commission_once(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->fundedUser(20000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        [$order] = $this->checkout($buyer, $product, $link->uuid);

        app(ResellerService::class)->creditForOrder($order);
        app(ResellerService::class)->creditForOrder($order->refresh());

        $this->assertSame(1, ResellerEarning::query()->where('order_id', $order->id)->count());
        $this->assertSame(1000, $this->balance($reseller));
    }

    public function test_a_link_only_follows_the_product_it_was_made_for(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->fundedUser(20000);

        $vendor = $this->shop($owner);
        $teas = $this->product($vendor, 10000);
        $cups = $this->product($vendor, 10000);

        $program = $this->open($vendor, $teas, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        [, $item] = $this->checkout($buyer, $cups, $link->uuid);

        $this->assertNull($item->reseller_link_id);
        $this->assertSame(0, (int) $item->reseller_amount);
        $this->assertSame(10000, (int) $item->vendor_amount);
        $this->assertSame(0, $this->balance($reseller));
        $this->assertSame(10000, $this->balance($owner));
    }

    public function test_nobody_earns_on_their_own_purchase(): void
    {
        $reseller = $this->fundedUser(20000);
        $vendor = $this->shop($reseller);
        $product = $this->product($vendor, 10000);

        $stranger = User::factory()->create();
        $program = $this->open($vendor, $product, 1000);

        $service = app(ResellerService::class);

        // The shop owner cannot list a link for their own shelf.
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->join($program, $reseller);
    }

    public function test_a_member_buying_through_their_own_link_pays_nothing(): void
    {
        $owner = User::factory()->create();
        $reseller = $this->fundedUser(20000);
        $buyer = $this->fundedUser(20000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);

        $service = app(ResellerService::class);
        $link = $service->join($program, $reseller);

        $this->assertNull($service->resolve($link->uuid, $reseller));
        $this->assertNotNull($service->resolve($link->uuid, $buyer));

        [, $own] = $this->checkout($reseller, $product, $link->uuid);

        $this->assertNull($own->reseller_link_id);
        $this->assertSame(0, $this->balance($reseller) - 20000 + 10000);
    }

    public function test_a_payout_past_the_monthly_cap_waits_for_a_person(): void
    {
        config(['atutu.shop.reseller.monthly_cap' => 1500]);

        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->fundedUser(40000);
        $admin = User::factory()->admin()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $service = app(ResellerService::class);

        $first = $service->overview($reseller);
        $this->assertSame(0, $first['held_count']);

        [, $itemOne] = $this->checkout($buyer, $product, $link->uuid);

        $this->assertSame(1000, $this->balance($reseller));

        $this->postJson('/api/v1/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertCreated();
        $this->postJson('/api/v1/orders', [
            'fulfillment_type' => 'pickup',
            'use_wallet' => true,
            'reseller_token' => $link->uuid,
        ])->assertCreated();

        $second = ResellerEarning::query()->where('order_item_id', '!=', $itemOne->id)->firstOrFail();

        $this->assertSame(ResellerEarning::STATUS_PENDING, $second->status);
        $this->assertSame('Monthly reseller cap reached.', $second->hold_note);
        $this->assertSame(1000, $this->balance($reseller));

        $held = $service->overview($reseller);
        $this->assertSame(1, $held['held_count']);
        $this->assertSame(1500, $held['cap']);
        $this->assertSame(1000, $held['held_amount']);
        $this->assertSame(1000, $held['earned_month']);

        // Still over the cap, so a release is refused until the month turns.
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->release($second, $admin);
    }

    public function test_a_released_commission_reaches_the_wallet(): void
    {
        config(['atutu.shop.reseller.monthly_cap' => 500]);

        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->fundedUser(20000);
        $admin = User::factory()->admin()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        [, $item] = $this->checkout($buyer, $product, $link->uuid);

        $earning = ResellerEarning::query()->where('order_item_id', $item->id)->firstOrFail();
        $this->assertSame(ResellerEarning::STATUS_PENDING, $earning->status);

        $service = app(ResellerService::class);
        $released = $service->release($earning, $admin);

        $this->assertSame(ResellerEarning::STATUS_PAID, $released->status);
        $this->assertSame(1000, $this->balance($reseller));
        $this->assertSame('Released by Atutu.', $released->refresh()->hold_note);
        $this->assertNotNull($released->wallet_transaction_id);
    }

    public function test_cancelling_the_order_takes_the_commission_back(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->fundedUser(20000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        [$order] = $this->checkout($buyer, $product, $link->uuid);

        $this->assertSame(1000, $this->balance($reseller));

        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/orders/'.$order->id.'/cancel')->assertOk();

        $earning = ResellerEarning::query()->where('order_id', $order->id)->firstOrFail();

        $this->assertSame(ResellerEarning::STATUS_REVERSED, $earning->status);
        $this->assertNotNull($earning->reversed_at);
        $this->assertSame(0, $this->balance($reseller));
        $this->assertSame(0, $this->balance($owner));
        $this->assertSame(20000, $this->balance($buyer));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $reseller->id,
            'reason' => WalletTransaction::REASON_RESELLER_REVERSAL,
            'amount' => 1000,
        ]);

        $this->assertSame(0, $program->refresh()->sales_count);
        $this->assertSame(0, (int) $program->refresh()->paid_total);
    }

    public function test_the_catalogue_only_shows_approved_programmes(): void
    {
        config(['atutu.shop.reseller.require_approval' => true]);

        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/vendor/reseller', [
            'product_id' => $product->id,
            'commission_bps' => 1200,
            'pitch' => 'Best tea in the city.',
        ])->assertCreated()->assertJsonPath('data.status', ResellerProgram::STATUS_PENDING);

        Sanctum::actingAs($reseller);

        $this->getJson('/api/v1/reseller/catalogue')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $program = ResellerProgram::query()->firstOrFail();

        app(ResellerService::class)->review($program, true, $admin);

        $row = $this->getJson('/api/v1/reseller/catalogue?q=tea')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        $this->assertSame(1200, $row['commission_bps']);
        $this->assertSame('12%', $row['commission_label']);
        $this->assertSame(1200, $row['per_sale']);
        $this->assertNull($row['my_link']);
        $this->assertSame($product->id, $row['product']['id']);

        $joined = $this->postJson('/api/v1/reseller/programs/'.$program->id.'/join', ['channel' => 'chat'])
            ->assertCreated()
            ->assertJsonPath('data.status', ResellerLink::STATUS_ACTIVE)
            ->json('data');

        $this->assertStringContainsString($joined['uuid'], $joined['share_url'] ?? '');

        $again = $this->postJson('/api/v1/reseller/programs/'.$program->id.'/join')
            ->assertCreated()
            ->json('data');

        $this->assertSame($joined['id'], $again['id']);

        $shelf = $this->getJson('/api/v1/reseller/overview')->assertOk()->json('data');

        $this->assertSame(1, $shelf['active_links']);
        $this->assertSame(1, count($shelf['links']));
        $this->assertSame(1200, $shelf['links'][0]['commission_bps']);
        $this->assertSame($program->id, $shelf['links'][0]['program']['id']);

        $this->getJson('/api/v1/reseller/catalogue')
            ->assertOk()
            ->assertJsonPath('data.0.my_link.clicks', 0);

        $this->postJson('/api/v1/reseller/links/'.$joined['id'], ['resume' => false])
            ->assertOk()
            ->assertJsonPath('data.status', ResellerLink::STATUS_PAUSED);
    }

    public function test_the_public_preview_counts_a_click_and_hides_a_closed_programme(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $preview = $this->getJson('/api/v1/reseller/links/'.$link->uuid)
            ->assertOk()
            ->assertJsonPath('data.token', $link->uuid)
            ->assertJsonPath('data.product.id', $product->id)
            ->json('data');

        $this->assertSame('10%', $preview['commission_label']);
        $this->assertSame(1, $link->refresh()->clicks_count);
        $this->assertSame(1, $program->refresh()->clicks_count);

        app(ResellerService::class)->close($program);

        $this->getJson('/api/v1/reseller/links/'.$link->uuid)->assertNotFound();
        $this->getJson('/api/v1/reseller/links/01ABCDEF0123456789ABCDEF01')->assertNotFound();
    }

    public function test_a_shop_manages_its_own_programmes_only(): void
    {
        $owner = $this->fundedUser(0);
        $other = User::factory()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);

        $foreignVendor = $this->shop($other);
        $foreign = $this->open($foreignVendor, $this->product($foreignVendor, 8000), 500);

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/vendor/reseller')
            ->assertOk()
            ->assertJsonCount(1, 'data.programs')
            ->assertJsonPath('data.require_approval', false)
            ->assertJsonPath('data.default_bps', 1000);

        $this->patchJson('/api/v1/vendor/reseller/'.$program->id, [
            'commission_bps' => 1500,
            'pitch' => 'Now with a better cut.',
        ])->assertOk()->assertJsonPath('data.commission_bps', 1500);

        $this->postJson('/api/v1/vendor/reseller/'.$program->id.'/close')
            ->assertOk()
            ->assertJsonPath('data.status', ResellerProgram::STATUS_PAUSED);

        $this->postJson('/api/v1/vendor/reseller/'.$program->id.'/reopen')
            ->assertOk()
            ->assertJsonPath('data.status', ResellerProgram::STATUS_ACTIVE);

        $this->postJson('/api/v1/vendor/reseller/'.$foreign->id.'/close')->assertForbidden();

        // A rate outside the platform band is refused rather than clamped.
        $this->patchJson('/api/v1/vendor/reseller/'.$program->id, ['commission_bps' => 9000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('commission_bps');

        $this->assertSame(ResellerLink::STATUS_ACTIVE, $program->links()->firstOrFail()->refresh()->status);
    }

    public function test_a_rate_change_reopens_the_review_queue_and_tells_the_sellers(): void
    {
        config(['atutu.shop.reseller.require_approval' => true]);

        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);

        $service = app(ResellerService::class);
        $program = $service->open($vendor, $product, $owner, 1000);
        $service->review($program, true, $admin, 'Looks good');
        $link = $service->join($program, $reseller);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $owner->id,
            'type' => 'reseller.program',
        ]);

        $service->update($program->refresh(), 2000);

        $this->assertSame(ResellerProgram::STATUS_PENDING, $program->refresh()->status);
        $this->assertNull($program->reviewed_at);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reseller->id,
            'type' => 'reseller.program',
        ]);
        $this->assertTrue($link->refresh()->isOpen() === false);
    }

    public function test_the_income_hub_offers_reselling_as_a_way_to_earn(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->open($vendor, $product, 1000);

        app(ResellerService::class)->join($program, $member);

        Sanctum::actingAs($member);

        $streams = collect($this->getJson('/api/v1/income/opportunities')->assertOk()->json('data.streams'));
        $resell = $streams->firstWhere('key', 'resell');

        $this->assertNotNull($resell);
        $this->assertSame('active', $resell['status']);
        $this->assertSame(0, $resell['earned_30d']);
    }
}
