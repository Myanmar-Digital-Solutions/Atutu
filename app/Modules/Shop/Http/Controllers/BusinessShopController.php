<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\BusinessResource;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Http\Resources\VendorResource;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ShopCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BusinessShopController extends Controller
{
    public function __construct(private readonly ShopCatalogService $catalog)
    {
    }

    public function show(Request $request, Business $business): JsonResponse
    {
        if (! $business->is_active || $business->trashed()) {
            abort(404);
        }

        $business->load([
            'area',
            'diningVenue',
            'vendors' => fn ($query) => $query
                ->withCount('products')
                ->with(['businessSubscriptions' => fn ($query) => $query->current()->with('plan')]),
        ]);
        $vendors = $business->vendors
            ->filter(fn (Vendor $vendor) => $vendor->status === Vendor::STATUS_ACTIVE)
            ->values();

        if ($vendors->isEmpty()) {
            abort(404);
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);
        $offset = ($page - 1) * $limit;

        $products = $this->catalog->visibleProducts()
            ->whereIn('vendor_id', $vendors->pluck('id'))
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit + 1)
            ->get();

        $hasMore = $products->count() > $limit;
        $products = $products->take($limit);

        return response()->json([
            'business' => (new BusinessResource($business))->resolve($request),
            'vendor' => (new VendorResource($vendors->first()))->resolve($request),
            'vendors' => $vendors
                ->map(fn (Vendor $vendor) => (new VendorResource($vendor))->resolve($request))
                ->values()
                ->all(),
            'products' => [
                'data' => $products
                    ->map(fn (Product $product) => (new ProductResource($product))->resolve($request))
                    ->values()
                    ->all(),
                'has_more' => $hasMore,
                'page' => $page,
            ],
        ]);
    }
}
