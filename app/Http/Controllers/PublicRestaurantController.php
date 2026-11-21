<?php

namespace App\Http\Controllers;

use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\RestaurantService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Public, sign-in-free restaurant page for sharing and search engines.
 */
class PublicRestaurantController extends Controller
{
    public function show(Request $request, string $slug, RestaurantService $restaurants): View
    {
        $vendor = $restaurants->find($slug);

        abort_if($vendor === null, 404);

        $business = $vendor->businesses->first();
        $menu = $restaurants->menu($vendor, $request);

        $reviews = collect();
        $reviewCount = 0;

        if ($business !== null) {
            $reviewCount = BusinessReview::query()->where('business_id', $business->id)->count();
            $reviews = BusinessReview::query()
                ->with('user:id,name')
                ->where('business_id', $business->id)
                ->latest('id')
                ->limit(12)
                ->get();
        }

        $vendor->setAttribute('offer_label', $this->offerLabel($restaurants, $vendor));

        return view('restaurants.public', [
            'restaurant' => $vendor,
            'business' => $business,
            'categories' => $menu['categories'],
            'uncategorized' => $menu['uncategorized'],
            'vouchers' => $restaurants->vouchersFor($vendor),
            'reviews' => $reviews,
            'reviewCount' => $reviewCount,
            'currency' => (string) ($vendor->products()->value('currency')
                ?: config('atutu.shop.currency', 'MMK')),
            'appUrl' => rtrim((string) config('app.url'), '/').'/web/?restaurant='.$vendor->slug,
        ]);
    }

    private function offerLabel(RestaurantService $restaurants, Vendor $vendor): ?string
    {
        $vouchers = $restaurants->vouchersFor($vendor);

        return $vouchers[0]['label'] ?? null;
    }
}
