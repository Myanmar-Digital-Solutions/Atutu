<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductRoyaltySplit;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\RoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorRoyaltyController extends Controller
{
    public function __construct(private readonly RoyaltyService $royalties) {}

    public function publishers(Request $request): JsonResponse
    {
        $this->vendor($request);

        return response()->json([
            'data' => Publisher::query()
                ->where('status', Publisher::STATUS_ACTIVE)
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'logo_url'])
                ->map(fn (Publisher $publisher): array => [
                    'id' => $publisher->id,
                    'name' => $publisher->name,
                    'slug' => $publisher->slug,
                    'logo_url' => $publisher->logo_url,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        return response()->json(['data' => $this->royalties->payload($product)]);
    }

    public function update(Request $request, Product $product, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        if (! $product->isEbook()) {
            throw ValidationException::withMessages([
                'credits' => ['Royalty credits are only available for eBook products.'],
            ]);
        }

        $validated = $request->validate([
            'publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'credits' => ['nullable', 'array', 'max:20'],
            'credits.*.role' => ['required', Rule::in(ProductRoyaltySplit::ROLES)],
            'credits.*.name' => ['nullable', 'string', 'max:160'],
            'credits.*.user_phone' => ['nullable', 'string', 'max:20'],
            'credits.*.publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'credits.*.share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        if (array_key_exists('publisher_id', $validated)) {
            $publisherId = $validated['publisher_id'];

            if ($publisherId !== null) {
                $publisher = Publisher::query()->find($publisherId);

                if ($publisher === null || ! $publisher->isActive()) {
                    throw ValidationException::withMessages([
                        'publisher_id' => ['Choose an active publisher.'],
                    ]);
                }
            }

            $product->forceFill(['publisher_id' => $publisherId])->save();
        }

        if (array_key_exists('credits', $validated)) {
            $this->royalties->syncSplits($product, $validated['credits'] ?? []);
        }

        $audit->log('vendor.product_royalty_updated', $request->user(), $product, [
            'publisher_id' => $product->publisher_id,
            'credits' => count($validated['credits'] ?? []),
        ]);

        return response()->json(['data' => $this->royalties->payload($product->refresh())]);
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if (! $vendor->isActive()) {
            abort(403, 'Your shop is not active.');
        }

        return $vendor;
    }

    private function assertOwner(Vendor $vendor, Product $product): void
    {
        if ($product->vendor_id !== $vendor->id) {
            abort(404);
        }
    }
}
