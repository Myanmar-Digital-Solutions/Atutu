<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\InventoryTransaction;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VendorInventoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $vendor = $this->vendor($request);
        $threshold = $this->threshold();

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'stock' => ['nullable', Rule::in(['in_stock', 'low_stock', 'out_of_stock'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);
        $page = (int) ($validated['page'] ?? 1);

        $query = Product::query()
            ->where('vendor_id', $vendor->id)
            ->with('variants');

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function ($query) use ($term): void {
                $query->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('brand', 'like', $term);
            });
        }

        match ($validated['stock'] ?? null) {
            'in_stock' => $query->where('stock_quantity', '>', 0),
            'low_stock' => $query->where('stock_quantity', '>', 0)
                ->where('stock_quantity', '<=', $threshold),
            'out_of_stock' => $query->where('stock_quantity', '<=', 0),
            default => null,
        };

        $products = $query
            ->orderBy('stock_quantity')
            ->orderByDesc('id')
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        $hasMore = $products->count() > $limit;

        return response()->json([
            'data' => $products
                ->take($limit)
                ->map(fn (Product $product) => $this->payload($product, $threshold))
                ->values()
                ->all(),
            'page' => $page,
            'has_more' => $hasMore,
            'low_stock_threshold' => $threshold,
            'summary' => [
                'products' => Product::query()->where('vendor_id', $vendor->id)->count(),
                'low_stock' => Product::query()
                    ->where('vendor_id', $vendor->id)
                    ->where('stock_quantity', '>', 0)
                    ->where('stock_quantity', '<=', $threshold)
                    ->count(),
                'out_of_stock' => Product::query()
                    ->where('vendor_id', $vendor->id)
                    ->where('stock_quantity', '<=', 0)
                    ->count(),
            ],
        ]);
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $product->load(['variants', 'images']);

        $history = InventoryTransaction::query()
            ->where('product_id', $product->id)
            ->with('actor')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $threshold = $this->threshold();

        return response()->json([
            'product' => $this->payload($product, $threshold),
            'history' => $history
                ->map(fn (InventoryTransaction $transaction) => $this->transactionPayload($transaction))
                ->values()
                ->all(),
        ]);
    }

    public function adjust(
        Request $request,
        Product $product,
        InventoryService $inventory,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'reason' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($product->isDigital()) {
            return response()->json([
                'message' => 'Digital products do not track stock.',
            ], 422);
        }

        $variant = isset($validated['product_variant_id'])
            ? ProductVariant::query()->findOrFail((int) $validated['product_variant_id'])
            : null;

        $transaction = $inventory->adjust(
            $product,
            $variant,
            (int) $validated['quantity'],
            $validated['reason'] ?? 'manual',
            $request->user(),
            $validated['note'] ?? null,
        );

        $audit->log('vendor.inventory_adjusted', $request->user(), $product, [
            'product_variant_id' => $variant?->id,
            'before' => $transaction->quantity_before,
            'after' => $transaction->quantity_after,
        ]);

        $product->refresh()->load(['variants', 'images']);

        return response()->json([
            'product' => $this->payload($product, $this->threshold()),
            'transaction' => $this->transactionPayload($transaction),
        ]);
    }

    public function history(Request $request, Product $product): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $query = InventoryTransaction::query()
            ->where('product_id', $product->id)
            ->with('actor')
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        return response()->json([
            'data' => $rows
                ->take($limit)
                ->map(fn (InventoryTransaction $transaction) => $this->transactionPayload($transaction))
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Product $product, int $threshold): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'image_url' => $product->image_url,
            'product_type' => $product->product_type,
            'is_active' => (bool) $product->is_active,
            'stock_quantity' => (int) $product->stock_quantity,
            'in_stock' => ! $product->isDigital() && $product->stock_quantity > 0,
            'low_stock' => ! $product->isDigital()
                && $product->stock_quantity > 0
                && $product->stock_quantity <= $threshold,
            'variants' => $product->relationLoaded('variants')
                ? $product->variants->map(fn (ProductVariant $variant) => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'sku' => $variant->sku,
                    'stock_quantity' => (int) $variant->stock_quantity,
                    'low_stock' => $variant->stock_quantity > 0
                        && $variant->stock_quantity <= $threshold,
                    'is_active' => (bool) $variant->is_active,
                ])->values()->all()
                : [],
            'updated_at' => optional($product->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionPayload(InventoryTransaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'type' => $transaction->type,
            'quantity_delta' => (int) $transaction->quantity_delta,
            'quantity_before' => (int) $transaction->quantity_before,
            'quantity_after' => (int) $transaction->quantity_after,
            'product_variant_id' => $transaction->product_variant_id,
            'order_id' => $transaction->order_id,
            'return_request_id' => $transaction->shop_return_request_id,
            'reason' => $transaction->reason,
            'note' => $transaction->note,
            'actor' => $transaction->actor === null ? null : [
                'id' => $transaction->actor->id,
                'name' => $transaction->actor->name,
            ],
            'created_at' => optional($transaction->created_at)->toIso8601String(),
        ];
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if ($vendor->isPending()) {
            abort(403, 'Your seller application is still under review.');
        }

        if ($vendor->isRejected()) {
            abort(403, 'Your seller application was rejected. Update it and resubmit.');
        }

        if (! $vendor->isActive()) {
            abort(403, 'Your shop is suspended. Contact support.');
        }

        return $vendor;
    }

    private function assertOwner(Vendor $vendor, Product $product): void
    {
        if ((int) $product->vendor_id !== (int) $vendor->id) {
            abort(404);
        }
    }

    private function threshold(): int
    {
        return max(0, (int) config('atutu.shop.low_stock_threshold', 5));
    }
}
