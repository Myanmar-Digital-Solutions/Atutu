<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\InventoryTransaction;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Models\ShopReturnRequest;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function record(
        Product $product,
        ?ProductVariant $variant,
        string $type,
        int $delta,
        int $before,
        int $after,
        array $attributes = [],
    ): InventoryTransaction {
        $order = $attributes['order'] ?? null;
        $returnRequest = $attributes['return_request'] ?? null;
        $actor = $attributes['actor'] ?? null;

        return InventoryTransaction::query()->create([
            'vendor_id' => $product->vendor_id,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'order_id' => $order instanceof Order ? $order->id : null,
            'shop_return_request_id' => $returnRequest instanceof ShopReturnRequest
                ? $returnRequest->id
                : null,
            'actor_id' => $actor instanceof User ? $actor->id : null,
            'type' => $type,
            'quantity_delta' => $delta,
            'quantity_before' => $before,
            'quantity_after' => $after,
            'reason' => $attributes['reason'] ?? null,
            'note' => $attributes['note'] ?? null,
        ]);
    }

    /**
     * Set an absolute stock level and write a ledger row.
     */
    public function adjust(
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        ?string $reason = null,
        ?User $actor = null,
        ?string $note = null,
    ): InventoryTransaction {
        if ($quantity < 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Stock cannot be negative.'],
            ]);
        }

        return DB::transaction(function () use ($product, $variant, $quantity, $reason, $actor, $note) {
            $target = $this->lockTarget($product, $variant);
            $before = (int) $target->stock_quantity;
            $delta = $quantity - $before;

            $target->forceFill(['stock_quantity' => $quantity])->save();

            return $this->record(
                $product,
                $variant,
                InventoryTransaction::TYPE_ADJUSTMENT,
                $delta,
                $before,
                $quantity,
                ['reason' => $reason, 'actor' => $actor, 'note' => $note],
            );
        });
    }

    public function restock(
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        ShopReturnRequest $returnRequest,
        ?User $actor = null,
        string $note = 'Returned item restocked',
    ): InventoryTransaction {
        if ($quantity < 1) {
            throw ValidationException::withMessages([
                'quantity' => ['Quantity must be at least one.'],
            ]);
        }

        return DB::transaction(function () use ($product, $variant, $quantity, $returnRequest, $actor, $note) {
            $target = $this->lockTarget($product, $variant);
            $before = (int) $target->stock_quantity;
            $after = $before + $quantity;

            $target->forceFill(['stock_quantity' => $after])->save();

            return $this->record(
                $product,
                $variant,
                InventoryTransaction::TYPE_RETURN,
                $quantity,
                $before,
                $after,
                [
                    'reason' => 'return',
                    'actor' => $actor,
                    'note' => $note,
                    'order' => $returnRequest->order,
                    'return_request' => $returnRequest,
                ],
            );
        });
    }

    private function lockTarget(Product $product, ?ProductVariant $variant): Product|ProductVariant
    {
        if ($variant === null) {
            return Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        }

        if ((int) $variant->product_id !== (int) $product->id) {
            throw ValidationException::withMessages([
                'product_variant_id' => ['This option does not belong to the product.'],
            ]);
        }

        return ProductVariant::query()->whereKey($variant->id)->lockForUpdate()->firstOrFail();
    }
}
