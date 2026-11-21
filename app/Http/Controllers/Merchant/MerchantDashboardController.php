<?php

namespace App\Http\Controllers\Merchant;

use App\Modules\Mingalarpar\Services\MarketMerchantService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class MerchantDashboardController extends Controller
{
    public function index(Request $request, MarketMerchantService $merchants): View
    {
        $user = $request->user();

        $stats = $merchants->stats($user);
        $merchant = $stats['merchant']->load(['owner:id,name,phone']);
        $merchant->loadCount(['offers', 'locations']);

        $offers = $merchants->offers($user, ['limit' => 8]);
        $redemptions = $merchants->redemptions($user, ['limit' => 10]);
        $locations = $merchants->locations($user);

        $daily = collect($stats['daily'])->keyBy('day');
        $series = [];

        for ($day = Carbon::now()->subDays(29)->startOfDay(); $day->lte(Carbon::now()); $day->addDay()) {
            $key = $day->toDateString();
            $series[] = [
                'label' => $day->format('M j'),
                'value' => (int) ($daily[$key]['redemptions'] ?? 0),
            ];
        }

        $topOffers = $stats['top_offers']
            ->map(fn ($offer) => [
                'label' => $offer->title,
                'value' => (int) $offer->redemption_count,
            ]);

        return view('merchant.dashboard', compact(
            'merchant',
            'stats',
            'series',
            'topOffers',
            'offers',
            'redemptions',
            'locations',
        ));
    }
}
