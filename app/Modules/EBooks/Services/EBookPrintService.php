<?php

namespace App\Modules\EBooks\Services;

use App\Modules\EBooks\Models\EBookPrintEdition;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\CartService;
use App\Modules\Users\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * "Wun Zinn to Home": the paper copy of a book a member is reading on screen.
 *
 * There is deliberately no second order system here. A print edition is a pointer from the
 * digital title to an ordinary physical Shop product, and ordering one adds that product to
 * the cart — so stock, address, delivery, the courier board, refunds and the ledger all keep
 * working the way they do for every other object Atutu sells. What this class owns is only
 * the seam between the two rows and the delivery-fee promise.
 */
class EBookPrintService
{
    public function __construct(private readonly CartService $cart) {}

    /**
     * @return array<string, mixed>|null
     */
    public function edition(Product $product): ?array
    {
        $edition = EBookPrintEdition::query()->where('product_id', $product->id)->first();

        if ($edition === null) {
            return null;
        }

        $physical = $edition->physical;

        return $edition->payload() + [
            'name' => $physical?->name,
            'price' => $physical === null ? null : (int) $physical->effectivePrice(),
            'currency' => $physical?->currency ?: config('atutu.ebooks.currency', 'MMK'),
            'cover_url' => $physical?->image_url,
            'in_stock' => $physical instanceof Product && $physical->inStock(),
            'orderable' => $physical instanceof Product && $physical->isOrderable() && $edition->is_available,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function link(Product $digital, ?Product $physical, array $data = []): EBookPrintEdition
    {
        $row = EBookPrintEdition::query()->firstOrNew(['product_id' => $digital->id]);

        $row->fill([
            'physical_product_id' => $physical?->id,
            'note' => isset($data['note']) ? mb_substr(trim((string) $data['note']), 0, 400) : $row->note,
            'note_my' => isset($data['note_my']) ? mb_substr(trim((string) $data['note_my']), 0, 400) : $row->note_my,
            'delivery_fee' => max(0, (int) ($data['delivery_fee'] ?? $row->delivery_fee ?? 0)),
            'free_delivery' => (bool) ($data['free_delivery'] ?? $row->free_delivery ?? config('atutu.ebooks.print.free_delivery', true)),
            'is_available' => (bool) ($data['is_available'] ?? $row->is_available ?? true),
        ]);

        $row->save();

        return $row;
    }

    public function unlink(Product $digital): void
    {
        EBookPrintEdition::query()->where('product_id', $digital->id)->delete();
    }

    /**
     * Put the paper copy in the cart. Returns the cart summary so the caller can show the
     * member what they now owe and where it is going, without a second request.
     *
     * @return array<string, mixed>
     */
    public function order(User $user, Product $digital, int $quantity = 1): array
    {
        if (! config('atutu.ebooks.print.enabled', true)) {
            throw ValidationException::withMessages(['print' => ['Home delivery of print copies is turned off.']]);
        }

        $edition = EBookPrintEdition::query()->where('product_id', $digital->id)->first();
        $physical = $edition?->physical;

        if ($edition === null || ! $edition->is_available || ! $physical instanceof Product) {
            throw ValidationException::withMessages(['print' => ['This title has no print edition right now.']]);
        }

        if (! $physical->isOrderable()) {
            throw ValidationException::withMessages(['print' => ['The print edition is not on sale at the moment.']]);
        }

        if ($physical->requiresVariant()) {
            throw ValidationException::withMessages([
                'print' => ['Choose an edition (paperback or hardcover) from the shop page for this book.'],
            ]);
        }

        $quantity = max(1, min(10, $quantity));

        if ($physical->tracksStock() && (int) $physical->stock_quantity < $quantity) {
            throw ValidationException::withMessages([
                'print' => ['Only '.max(0, (int) $physical->stock_quantity).' copies are in stock.'],
            ]);
        }

        $item = CartItem::query()->firstOrNew([
            'user_id' => $user->id,
            'product_id' => $physical->id,
            'variant_key' => CartItem::keyFor(null, []),
        ]);

        $item->quantity = min(10, (int) ($item->quantity ?? 0) + $quantity);
        $item->save();

        $summary = $this->cart->summary($user, Order::FULFILLMENT_DELIVERY);

        return [
            'added' => [
                'product_id' => (int) $physical->id,
                'name' => $physical->name,
                'quantity' => (int) $item->quantity,
                'price' => (int) $physical->effectivePrice(),
                'currency' => $physical->currency ?: config('atutu.ebooks.currency', 'MMK'),
            ],
            'delivery_fee' => $edition->deliveryCost(),
            'free_delivery' => (bool) $edition->free_delivery,
            'cart' => $summary,
            'next' => 'shop.checkout',
        ];
    }
}
