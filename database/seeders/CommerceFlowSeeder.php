<?php

namespace Database\Seeders;

use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\CheckoutService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Seeder;

/**
 * Drives the real checkout pipeline — cart, placement, wallet settlement — through
 * the same service the HTTP layer uses, so seeded orders carry genuine payments,
 * event rows and wallet legs instead of hand-inserted fixtures.
 *
 * Two orders on purpose: one settled from the wallet, one left standing on its
 * payment window, because an order list where every row is already paid shows
 * nothing of the state an operator actually has to act on.
 *
 * Each order is resumable by its cart line, so a re-run skips whatever the
 * previous run already wrote instead of double-seeding.
 */
class CommerceFlowSeeder extends Seeder
{
    public function run(): void
    {
        // Seeding must not depend on a running websocket server; broadcast
        // listeners still fire, the wire just goes nowhere.
        config(['broadcasting.default' => 'null']);

        $buyer = $this->user();
        $product = $this->product();

        $this->topUp($buyer, 2 * (int) $product->price);

        $checkout = app(CheckoutService::class);

        $this->order($checkout, $buyer, $product, quantity: 2, settle: true);
        $this->order($checkout, $buyer, $product, quantity: 1, settle: false);
    }

    private function order(CheckoutService $checkout, User $buyer, Product $product, int $quantity, bool $settle): void
    {
        if (Order::query()
            ->where('user_id', $buyer->id)
            ->whereHas('items', fn ($query) => $query->where('product_id', $product->id)->where('quantity', $quantity))
            ->exists()) {
            return;
        }

        CartItem::query()->updateOrCreate(
            [
                'user_id' => $buyer->id,
                'product_id' => $product->id,
                'product_variant_id' => null,
                'quantity' => $quantity,
            ],
        );

        // The wallet path settles inside placement; without it the order is
        // left unpaid on its payment window, which is the second scene.
        $checkout->place($buyer, ['use_wallet' => $settle]);
    }

    private function topUp(User $buyer, int $needed): void
    {
        $wallets = app(WalletService::class);
        $balance = (int) $wallets->wallet($buyer)->balance;

        if ($balance >= $needed) {
            return;
        }

        $wallets->credit(
            $buyer,
            $needed * 2,
            WalletTransaction::REASON_TOPUP,
            null,
            'Shop demo float',
        );
    }

    private function user(): User
    {
        $user = User::query()->byPhone('+959200000004')->first();

        if ($user === null) {
            $user = User::query()->create([
                'phone' => '+959200000004',
                'name' => 'Commerce Demo Buyer',
            ]);
        }

        if ($user->username === null && ! User::query()->byUsername('commercedemo')->exists()) {
            $user->forceFill(['username' => 'commercedemo'])->save();
        }

        return $user;
    }

    private function product(): Product
    {
        return Product::query()->updateOrCreate(
            ['slug' => 'demo-shan-tea-set'],
            [
                'name' => 'Shan tea set',
                'sku' => 'SKU-DEMO-TEA',
                'price' => 2000,
                'currency' => 'ATT',
                'stock_quantity' => 50,
                'is_active' => true,
            ],
        );
    }
}
