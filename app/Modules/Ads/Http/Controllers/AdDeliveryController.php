<?php

namespace App\Modules\Ads\Http\Controllers;

use App\Modules\Ads\Http\Resources\ServedAdResource;
use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Ads\Services\AdService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdDeliveryController extends Controller
{
    public function serve(Request $request, AdService $ads): JsonResponse
    {
        $validated = $request->validate([
            'slot' => ['nullable', 'string', 'max:30'],
        ]);

        $slot = (string) ($validated['slot'] ?? config('atutu.ads.slot', AdCampaign::SLOT_MINI_APPS));
        $ad = $ads->serve($request->user(), $slot);

        return response()->json([
            'ad' => $ad === null
                ? null
                : (new ServedAdResource($ad))->resolve($request),
        ]);
    }

    public function click(Request $request, AdService $ads, AdCampaign $ad): JsonResponse
    {
        $ads->recordClick($request->user(), $ad);

        return response()->json(['ok' => true]);
    }
}
