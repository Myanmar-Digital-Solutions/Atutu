<?php

namespace App\Http\Controllers\Admin;

use App\Modules\Analytics\Services\AnalyticsService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminAnalyticsController extends Controller
{
    public function __invoke(Request $request, AnalyticsService $analytics): View
    {
        $days = (int) $request->query('days', config('atutu.analytics.default_days', 7));
        $days = in_array($days, [7, 14, 30, 90], true) ? $days : 7;

        $stickiness = $analytics->stickiness();
        $funnel = $analytics->conversionFunnel($days);
        $miniApps = $analytics->miniAppUsage($days);
        $geo = $analytics->geography($days);

        return view('admin.analytics.index', [
            'days' => $days,
            'overview' => $analytics->overview($days),
            'series' => $analytics->series($days),
            'topProducts' => $analytics->topProducts(30),
            'orderStatuses' => $analytics->orderStatuses(),
            'paymentStatuses' => $analytics->paymentStatuses(),
            'stickiness' => $stickiness,
            'retention' => $analytics->retention(),
            'funnel' => $funnel,
            'miniApps' => $miniApps,
            'geo' => $geo,
        ]);
    }
}
