<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ResellerEarning;
use App\Modules\Shop\Models\ResellerLink;
use App\Modules\Shop\Models\ResellerProgram;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ResellerService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The reseller money path: a share link carved out of the shop's own payout at
 * checkout, settled once, held when it passes the monthly cap and taken back
 * when the order dies. The buyer's total never moves — only who receives it.
 */
class ResellerCommissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['atutu.shop.reseller.require_approval' => false]);
    }

    private function shop(User $owner): Vendor
    {
        return Vendor::query()->create([
            'user_id' => $owner->id,
            'name' => 'Lettaphet Tea',
            'slug' => 'lettaphet-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 0,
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

    private function buyer(int $balance): User
    {
        $user = User::factory()->create();

        app(WalletService::class)->credit($user, $balance, WalletTransaction::REASON_TOPUP);

        return $user;
    }

    private function balance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    private function program(Vendor $vendor, Product $product, int $bps = 1000): ResellerProgram
    {
        return app(ResellerService::class)->open($vendor, $product, $vendor->user, $bps, 'Share our tea');
    }

    private function checkout(User $buyer, Product $product, ?string $token = null): Order
    {
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/shop/cart', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk();

        $id = (int) $this->postJson('/api/v1/orders', [
            'fulfillment_type' => Order::FULFILLMENT_PICKUP,
            'contact_phone' => '09777777777',
            'use_wallet' => true,
            'reseller_token' => $token,
        ])->assertCreated()->json('data.id');

        return Order::query()->findOrFail($id);
    }

    public function test_a_share_link_carves_its_commission_out_of_the_shop_payout(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(20000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);

        $link = app(ResellerService::class)->join($program, $reseller);

        $this->assertStringContainsString((string) $link->uuid, $link->shareUrl());

        $order = $this->checkout($buyer, $product, (string) $link->uuid);
        $item = $order->items()->firstOrFail();

        $this->assertSame(10000, (int) $order->total);
        $this->assertSame(10000, (int) $item->line_total);
        $this->assertSame(0, (int) $item->commission_amount);
        $this->assertSame(9000, (int) $item->vendor_amount);
        $this->assertSame(1000, (int) $item->reseller_amount);
        $this->assertSame(1000, (int) $item->reseller_bps);
        $this->assertSame($link->id, (int) $item->reseller_link_id);

        $this->assertSame(9000, $this->balance($owner));
        $this->assertSame(1000, $this->balance($reseller));
        $this->assertSame(10000, $this->balance($buyer));

        $earning = ResellerEarning::query()->where('order_item_id', $item->id)->firstOrFail();

        $this->assertSame(ResellerEarning::STATUS_PAID, $earning->status);
        $this->assertSame($link->id, (int) $earning->reseller_link_id);
        $this->assertSame($program->id, (int) $earning->reseller_program_id);
        $this->assertSame(1000, (int) $earning->amount);
        $this->assertNotNull($earning->wallet_transaction_id);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $reseller->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'reason' => WalletTransaction::REASON_RESELLER_EARNING,
            'amount' => 1000,
        ]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reseller->id,
            'type' => 'reseller.earning',
        ]);

        $this->assertSame(1, (int) $program->refresh()->sales_count);
        $this->assertSame(1000, (int) $program->refresh()->paid_total);
        $this->assertSame(1, (int) $link->refresh()->sales_count);
    }

    public function test_the_platform_fee_still_comes_off_the_top_of_a_shared_sale(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(20000);

        $vendor = $this->shop($owner);
        $vendor->forceFill(['commission_rate' => 10])->save();

        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 2000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $order = $this->checkout($buyer, $product, (string) $link->uuid);
        $item = $order->items()->firstOrFail();

        // 10000 in, 1000 to the platform, then 20% of the shop's 9000 to the reseller.
        $this->assertSame(1000, (int) $item->commission_amount);
        $this->assertSame(7200, (int) $item->vendor_amount);
        $this->assertSame(1800, (int) $item->reseller_amount);
        $this->assertSame(7200, $this->balance($owner));
        $this->assertSame(1800, $this->balance($reseller));
        $this->assertSame(10000, $this->balance($buyer));
    }

    public function test_settlement_twice_pays_the_commission_once(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(20000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $order = $this->checkout($buyer, $product, (string) $link->uuid);

        $service = app(ResellerService::class);
        $service->creditForOrder($order);
        $service->creditForOrder($order->refresh());

        $this->assertSame(1, ResellerEarning::query()->where('order_id', $order->id)->count());
        $this->assertSame(1000, $this->balance($reseller));
    }

    public function test_a_link_only_follows_the_product_it_was_made_for(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(20000);

        $vendor = $this->shop($owner);
        $teas = $this->product($vendor, 10000);
        $cups = $this->product($vendor, 10000);

        $program = $this->program($vendor, $teas, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $order = $this->checkout($buyer, $cups, (string) $link->uuid);
        $item = $order->items()->firstOrFail();

        $this->assertNull($item->reseller_link_id);
        $this->assertSame(0, (int) $item->reseller_amount);
        $this->assertSame(10000, (int) $item->vendor_amount);
        $this->assertSame(0, $this->balance($reseller));
        $this->assertSame(10000, $this->balance($owner));
        $this->assertSame(0, ResellerEarning::query()->count());
    }

    public function test_nobody_shares_their_own_shop(): void
    {
        $owner = User::factory()->create();

        $vendor = $this->shop($owner);
        $program = $this->program($vendor, $this->product($vendor, 10000), 1000);

        $this->expectException(ValidationException::class);

        app(ResellerService::class)->join($program, $owner);
    }

    public function test_a_member_buying_through_their_own_link_earns_nothing(): void
    {
        $owner = User::factory()->create();
        $reseller = $this->buyer(20000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $link = app(ResellerService::class)->join($this->program($vendor, $product, 1000), $reseller);

        $service = app(ResellerService::class);

        $this->assertNull($service->resolve((string) $link->uuid, $reseller));
        $this->assertNull($service->resolve((string) $link->uuid, $owner));
        $this->assertNull($service->resolve(null, $owner));
        $this->assertNull($service->resolve('01ZXZXZXZXZXZXZXZXZXZXZXZX', $this->buyer(1)));
        $this->assertNotNull($service->resolve((string) $link->uuid, $this->buyer(1)));

        $order = $this->checkout($reseller, $product, (string) $link->uuid);

        $this->assertNull($order->items()->firstOrFail()->reseller_link_id);
        $this->assertSame(10000, $this->balance($reseller));
        $this->assertSame(10000, $this->balance($owner));
        $this->assertSame(0, ResellerEarning::query()->count());
    }

    public function test_a_payout_past_the_monthly_cap_waits_for_a_person(): void
    {
        config(['atutu.shop.reseller.monthly_cap' => 1500]);

        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(40000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $first = $this->checkout($buyer, $product, (string) $link->uuid);
        $second = $this->checkout($buyer, $product, (string) $link->uuid);

        $this->assertSame(1000, $this->balance($reseller));
        $this->assertSame(
            ResellerEarning::STATUS_PAID,
            ResellerEarning::query()->where('order_id', $first->id)->value('status'),
        );

        $held = ResellerEarning::query()->where('order_id', $second->id)->firstOrFail();

        $this->assertSame(ResellerEarning::STATUS_PENDING, $held->status);
        $this->assertSame('Monthly reseller cap reached.', $held->hold_note);
        $this->assertNull($held->wallet_transaction_id);

        $overview = app(ResellerService::class)->overview($reseller);

        $this->assertSame(1500, $overview['cap']);
        $this->assertSame(1, $overview['held_count']);
        $this->assertSame(1000, $overview['held_amount']);
        $this->assertSame(1000, $overview['earned_month']);
        $this->assertSame(2000, $overview['earned_total'] + $overview['held_amount']);
        $this->assertSame(1, $overview['active_links']);
        $this->assertSame(1, count($overview['links']));
        $this->assertSame(2, count($overview['earnings']));
        $this->assertSame((string) $link->uuid, $overview['links'][0]['token']);
        $this->assertSame(1, $overview['links'][0]['sales']);
    }

    public function test_an_admin_can_release_a_held_commission(): void
    {
        config(['atutu.shop.reseller.monthly_cap' => 1500]);

        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(40000);
        $admin = User::factory()->admin()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $this->checkout($buyer, $product, (string) $link->uuid);
        $second = $this->checkout($buyer, $product, (string) $link->uuid);

        $service = app(ResellerService::class);
        $held = ResellerEarning::query()->where('order_id', $second->id)->firstOrFail();

        // Over the cap, but a person has decided: the money moves anyway.
        $released = $service->release($held, $admin);

        $this->assertSame(ResellerEarning::STATUS_PAID, $released->status);
        $this->assertSame('Released by Atutu.', $released->hold_note);
        $this->assertNotNull($released->wallet_transaction_id);
        $this->assertSame(2000, $this->balance($reseller));
        $this->assertSame(2, (int) $program->refresh()->sales_count);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reseller->id,
            'type' => 'reseller.earning',
        ]);

        $this->expectException(ValidationException::class);
        $service->release($released, $admin);
    }

    public function test_a_held_commission_can_be_declined_instead_of_paid(): void
    {
        config(['atutu.shop.reseller.monthly_cap' => 100]);

        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(20000);
        $admin = User::factory()->admin()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $order = $this->checkout($buyer, $product, (string) $link->uuid);

        $held = ResellerEarning::query()->where('order_id', $order->id)->firstOrFail();

        $service = app(ResellerService::class);
        $voided = $service->void($held, $admin, 'Same buyer twice in a minute.');

        $this->assertSame(ResellerEarning::STATUS_VOIDED, $voided->status);
        $this->assertSame('Same buyer twice in a minute.', $voided->hold_note);
        $this->assertSame(0, $this->balance($reseller));
        $this->assertSame(0, (int) $program->refresh()->sales_count);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reseller->id,
            'type' => 'reseller.reversed',
        ]);

        $this->expectException(ValidationException::class);
        $service->void($voided, $admin);
    }

    public function test_the_admin_console_clears_the_reseller_queue(): void
    {
        config([
            'atutu.shop.reseller.monthly_cap' => 1500,
            'atutu.shop.reseller.require_approval' => true,
        ]);

        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(60000);
        $admin = User::factory()->admin()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);

        $this->assertSame(ResellerProgram::STATUS_PENDING, $program->status);

        $this->actingAs($admin);

        $this->get(route('admin.approvals.index'))
            ->assertOk()
            ->assertSee('Reseller cuts waiting')
            ->assertSee('Programmes to review');

        $this->get(route('admin.approvals.index', ['tab' => 'programs']))
            ->assertOk()
            ->assertSee('Lettaphet Tea')
            ->assertSee('10%');

        $this->post(route('admin.approvals.reseller.programs.reject', [
            'program' => $program->id,
            'reason' => 'Pitch names a competitor.',
        ]))->assertRedirect();

        $this->assertSame(ResellerProgram::STATUS_REJECTED, $program->refresh()->status);
        $this->assertSame('Pitch names a competitor.', $program->review_note);

        $this->post(route('admin.approvals.reseller.programs.approve', $program))->assertRedirect();

        $this->assertSame(ResellerProgram::STATUS_ACTIVE, $program->refresh()->status);

        $link = app(ResellerService::class)->join($program, $reseller);

        $this->checkout($buyer, $product, (string) $link->uuid);
        $second = $this->checkout($buyer, $product, (string) $link->uuid);
        $third = $this->checkout($buyer, $product, (string) $link->uuid);

        $held = ResellerEarning::query()->where('order_id', $second->id)->firstOrFail();
        $declined = ResellerEarning::query()->where('order_id', $third->id)->firstOrFail();

        $this->actingAs($admin);

        $this->get(route('admin.approvals.index', ['tab' => 'commissions']))
            ->assertOk()
            ->assertSee($reseller->name)
            ->assertSee('Monthly reseller cap reached.');

        $this->post(route('admin.approvals.reseller.commissions.release', $held))->assertRedirect();

        $this->assertSame(ResellerEarning::STATUS_PAID, $held->refresh()->status);
        $this->assertSame(2000, $this->balance($reseller));

        $this->post(route('admin.approvals.reseller.commissions.void', [
            'earning' => $declined->id,
            'reason' => 'Same buyer, same link, minutes apart.',
        ]))->assertRedirect();

        $this->assertSame(ResellerEarning::STATUS_VOIDED, $declined->refresh()->status);
        $this->assertSame('Same buyer, same link, minutes apart.', $declined->hold_note);
        $this->assertSame(2000, $this->balance($reseller));
        $this->assertNull($declined->wallet_transaction_id);

        $this->get(route('admin.approvals.index', ['tab' => 'commissions']))
            ->assertOk()
            ->assertSee('No commissions are being held');
    }

    public function test_cancelling_the_order_takes_the_commission_back(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();
        $buyer = $this->buyer(20000);

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $order = $this->checkout($buyer, $product, (string) $link->uuid);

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
            'type' => WalletTransaction::TYPE_DEBIT,
            'reason' => WalletTransaction::REASON_RESELLER_REVERSAL,
            'amount' => 1000,
        ]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reseller->id,
            'type' => 'reseller.reversed',
        ]);

        $this->assertSame(0, (int) $program->refresh()->sales_count);
        $this->assertSame(0, (int) $program->refresh()->paid_total);
        $this->assertSame(0, (int) $link->refresh()->sales_count);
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

        $this->getJson('/api/v1/reseller/catalogue')->assertOk()->assertJsonCount(0, 'data');

        $program = ResellerProgram::query()->firstOrFail();

        app(ResellerService::class)->review($program, true, $admin, 'Looks good');

        $row = $this->getJson('/api/v1/reseller/catalogue?q=tea')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        $this->assertSame(1200, $row['commission_bps']);
        $this->assertSame('12%', $row['commission_label']);
        $this->assertSame(1200, $row['per_sale']);
        $this->assertNull($row['my_link']);
        $this->assertSame($product->id, $row['product']['id']);
        $this->assertSame($vendor->id, $row['shop']['id']);

        $this->getJson('/api/v1/reseller/catalogue?q=zzz-nothing')->assertOk()->assertJsonCount(0, 'data');

        $joined = $this->postJson('/api/v1/reseller/programs/'.$program->id.'/join', ['channel' => 'chat'])
            ->assertCreated()
            ->assertJsonPath('data.status', ResellerLink::STATUS_ACTIVE)
            ->json('data');

        $again = $this->postJson('/api/v1/reseller/programs/'.$program->id.'/join')
            ->assertCreated()
            ->json('data');

        $this->assertSame($joined['id'], $again['id']);

        $shelf = $this->getJson('/api/v1/reseller/overview')->assertOk()->json('data');

        $this->assertSame(1, $shelf['active_links']);
        $this->assertSame(1200, $shelf['links'][0]['commission_bps']);
        $this->assertSame($product->id, $shelf['links'][0]['product']['id']);
        $this->assertSame($vendor->id, $shelf['links'][0]['shop']['id']);

        $this->getJson('/api/v1/reseller/catalogue')
            ->assertOk()
            ->assertJsonPath('data.0.my_link.clicks', 0)
            ->assertJsonPath('data.0.resellers', 1);

        $this->postJson('/api/v1/reseller/links/'.$joined['id'])
            ->assertOk()
            ->assertJsonPath('data.status', ResellerLink::STATUS_PAUSED);

        $this->postJson('/api/v1/reseller/links/'.$joined['id'], ['resume' => true])
            ->assertOk()
            ->assertJsonPath('data.status', ResellerLink::STATUS_ACTIVE);
    }

    public function test_the_public_preview_counts_a_click_and_hides_a_closed_programme(): void
    {
        $owner = User::factory()->create();
        $reseller = User::factory()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);
        $link = app(ResellerService::class)->join($program, $reseller);

        $preview = $this->getJson('/api/v1/reseller/links/'.$link->uuid)
            ->assertOk()
            ->assertJsonPath('data.token', (string) $link->uuid)
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonPath('data.shop.id', $vendor->id)
            ->json('data');

        $this->assertSame('10%', $preview['commission_label']);
        $this->assertSame(10000, $preview['product']['price']);
        $this->assertTrue($preview['product']['orderable']);
        $this->assertSame(1, (int) $link->refresh()->clicks_count);
        $this->assertSame(1, (int) $program->refresh()->clicks_count);

        app(ResellerService::class)->pause($link);

        $this->getJson('/api/v1/reseller/links/'.$link->uuid)->assertNotFound();

        app(ResellerService::class)->resume($link);
        app(ResellerService::class)->close($program);

        $this->getJson('/api/v1/reseller/links/'.$link->uuid)->assertNotFound();
    }

    public function test_a_shop_manages_its_own_programmes_only(): void
    {
        $owner = User::factory()->create();
        $neighbour = User::factory()->create();
        $reseller = User::factory()->create();

        $vendor = $this->shop($owner);
        $product = $this->product($vendor, 10000);
        $program = $this->program($vendor, $product, 1000);

        $foreignVendor = $this->shop($neighbour);
        $foreign = $this->program($foreignVendor, $this->product($foreignVendor, 8000), 500);

        app(ResellerService::class)->join($program, $reseller);

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/vendor/reseller')
            ->assertOk()
            ->assertJsonCount(1, 'data.programs')
            ->assertJsonPath('data.require_approval', false)
            ->assertJsonPath('data.default_bps', 1000)
            ->assertJsonPath('data.max_bps', 4000)
            ->assertJsonPath('data.programs.0.product.id', $product->id)
            ->assertJsonPath('data.programs.0.resellers', 1);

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

        // A rate outside the platform band is refused rather than quietly clamped.
        $this->patchJson('/api/v1/vendor/reseller/'.$program->id, ['commission_bps' => 9000])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonPath('error.details.commission_bps.0', 'Choose a commission between 2% and 40%.');

        $this->postJson('/api/v1/vendor/reseller', ['product_id' => $product->id, 'commission_bps' => 100])
            ->assertUnprocessable()
            ->assertJsonPath('error.details.commission_bps.0', 'Choose a commission between 2% and 40%.');

        $this->postJson('/api/v1/vendor/reseller', ['product_id' => $this->product($foreignVendor, 500)->id])
            ->assertUnprocessable()
            ->assertJsonPath('error.details.product_id', fn ($value) => is_array($value) && $value !== []);

        Sanctum::actingAs($reseller);

        $this->getJson('/api/v1/vendor/reseller')->assertForbidden();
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
        $this->assertFalse($link->refresh()->isOpen());

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reseller->id,
            'type' => 'reseller.program',
        ]);
    }

    public function test_the_income_hub_offers_reselling_as_a_way_to_earn(): void
    {
        $member = User::factory()->create();

        $vendor = $this->shop(User::factory()->create());
        $program = $this->program($vendor, $this->product($vendor, 10000), 1000);

        Sanctum::actingAs($member);

        $streams = collect($this->getJson('/api/v1/income/opportunities')->assertOk()->json('data'));
        $resell = $streams->firstWhere('key', 'resell');

        $this->assertNotNull($resell);
        $this->assertSame('open', $resell['status']);
        $this->assertSame('resell', $resell['action']);
        $this->assertSame(0, $resell['earned_30d']);

        app(ResellerService::class)->join($program, $member);

        $after = collect($this->getJson('/api/v1/income/opportunities')->assertOk()->json('data'))
            ->firstWhere('key', 'resell');

        $this->assertSame('active', $after['status']);
    }
}
