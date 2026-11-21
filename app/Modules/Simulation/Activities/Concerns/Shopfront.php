<?php

namespace App\Modules\Simulation\Activities\Concerns;

use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\CheckoutService;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\SimContext;

/**
 * Selling over a counter: the trading account, the goods and the order a neighbour places.
 *
 * A kitchen, a provision store and a publishing house are the same three steps in
 * the Shop module — a vendor, a listing, a cart line checked out — so the mechanics
 * live here once instead of three times. Money moves inside `CheckoutService`: the
 * buyer is debited and the vendor citizen credited through the ordinary
 * `vendor_sale` reason, which is why the activities using this trait report no
 * amount of their own.
 */
trait Shopfront
{
    /**
     * The citizen's own trading counter of a given kind, if they run one.
     */
    protected function counter(SimCitizen $citizen, string $vendorType): ?Vendor
    {
        if ($citizen->user === null) {
            return null;
        }

        return Vendor::query()
            ->where('user_id', $citizen->user->id)
            ->where('vendor_type', $vendorType)
            ->where('status', Vendor::STATUS_ACTIVE)
            ->first();
    }

    /**
     * One thing the counter is actually selling, chosen the same way every tick.
     */
    protected function goods(Vendor $vendor, SimContext $ctx, string $salt): ?Product
    {
        $ids = Product::query()
            ->where('vendor_id', $vendor->id)
            ->where('is_active', true)
            ->where(fn ($query) => $query
                ->whereNull('submission_status')
                ->orWhere('submission_status', Product::SUBMISSION_APPROVED))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $id = $ctx->rng->pick($salt.':'.$vendor->id, $ids);

        return $id === null ? null : Product::query()->find($id);
    }

    protected function askingPrice(Product $product): int
    {
        $sale = (int) ($product->sale_price ?? 0);
        $list = (int) $product->price;

        return $sale > 0 && $sale < $list ? $sale : $list;
    }

    /**
     * Whether the buyer's wallet could really carry this purchase.
     *
     * Checked before the cart is touched because a refused charge is not a skip the
     * engine can read afterwards — `CheckoutService` throws, and the town would
     * journal a failure for what is really just a poor neighbour.
     */
    protected function buyerCanPay(SimCitizen $buyer, int $price, SimContext $ctx): bool
    {
        return $price > 0 && $ctx->money->spendable($buyer) >= $price;
    }

    /**
     * Put one line in the buyer's cart and check it out as a collection.
     *
     * @return array{0: Order, 1: Product}|null
     */
    protected function sellTo(SimCitizen $buyer, SimContext $ctx, Product $product): ?array
    {
        if ($buyer->user === null) {
            return null;
        }

        CartItem::query()->create([
            'user_id' => $buyer->user->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        /** @var CheckoutService $checkout */
        $checkout = $ctx->service(CheckoutService::class);

        [$order] = $checkout->place($buyer->user, [
            'fulfillment_type' => Order::FULFILLMENT_PICKUP,
            'contact_phone' => $buyer->user->phone,
            'use_wallet' => true,
        ]);

        return [$order, $product];
    }
}
