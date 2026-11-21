<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\ShopFollow;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopFollowController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $follows = ShopFollow::query()
            ->where('user_id', $request->user()->id)
            ->with(['vendor' => fn ($query) => $query->withCount('products')])
            ->select('shop_follows.*')
            ->selectSub(function ($query): void {
                $query->from('shop_follows as followers')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('followers.vendor_id', 'shop_follows.vendor_id');
            }, 'followers_count')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $follows
                ->filter(fn (ShopFollow $follow) => $follow->vendor !== null)
                ->map(fn (ShopFollow $follow) => $this->vendorPayload(
                    $follow->vendor,
                    (int) ($follow->followers_count ?? 0),
                ) + [
                    'followed_at' => optional($follow->created_at)->toIso8601String(),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        if (! $vendor->isActive()) {
            abort(404);
        }

        $follow = ShopFollow::query()->firstOrCreate([
            'user_id' => $request->user()->id,
            'vendor_id' => $vendor->id,
        ]);

        return response()->json([
            'following' => true,
            'created' => $follow->wasRecentlyCreated,
            'followers_count' => ShopFollow::query()->where('vendor_id', $vendor->id)->count(),
        ], $follow->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, Vendor $vendor): JsonResponse
    {
        ShopFollow::query()
            ->where('user_id', $request->user()->id)
            ->where('vendor_id', $vendor->id)
            ->delete();

        return response()->json([
            'following' => false,
            'followers_count' => ShopFollow::query()->where('vendor_id', $vendor->id)->count(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function vendorPayload(Vendor $vendor, int $followersCount): array
    {
        return [
            'id' => $vendor->id,
            'name' => $vendor->name,
            'slug' => $vendor->slug,
            'description' => $vendor->description,
            'logo_url' => $vendor->logo_url,
            'city' => $vendor->city,
            'is_verified' => (bool) $vendor->is_verified,
            'is_active' => $vendor->isActive(),
            'products_count' => $this->productsCount($vendor),
            'followers_count' => $followersCount,
        ];
    }

    private function productsCount(Vendor $vendor): int
    {
        $count = $vendor->getAttribute('products_count');

        return $count !== null ? (int) $count : $vendor->products()->count();
    }
}
