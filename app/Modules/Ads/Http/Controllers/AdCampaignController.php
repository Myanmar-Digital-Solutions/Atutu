<?php

namespace App\Modules\Ads\Http\Controllers;

use App\Modules\Ads\Http\Resources\AdCampaignResource;
use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Ads\Models\AdDailyMetric;
use App\Modules\Ads\Services\AdService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdCampaignController extends Controller
{
    public function options(AdService $ads): JsonResponse
    {
        return response()->json($ads->options());
    }

    public function quote(Request $request, AdService $ads): JsonResponse
    {
        $config = (array) config('atutu.ads', []);
        $minBudget = max(1, (int) ($config['min_budget'] ?? 5000));
        $maxBudget = max($minBudget, (int) ($config['max_budget'] ?? 10000000));

        $validated = $request->validate([
            'budget' => ['required', 'integer', 'min:'.$minBudget, 'max:'.$maxBudget],
            'location' => ['nullable', 'string', Rule::in(array_keys((array) ($config['locations'] ?? [])))],
            'audience' => ['required', 'string', Rule::in(array_keys((array) ($config['audiences'] ?? [])))],
        ]);

        return response()->json($ads->quote(
            (int) $validated['budget'],
            $validated['location'] ?? null,
            (string) $validated['audience'],
        ));
    }

    public function index(Request $request, AdService $ads, WalletService $wallets): JsonResponse
    {
        $user = $request->user();
        $ads->settleExpired($user);

        $campaigns = AdCampaign::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json([
            'ads' => $campaigns
                ->map(fn (AdCampaign $campaign) => (new AdCampaignResource($campaign))->resolve($request))
                ->values()
                ->all(),
            'wallet' => $wallets->summary($user),
            'options' => $ads->options(),
        ]);
    }

    public function store(Request $request, AdService $ads, WalletService $wallets): JsonResponse
    {
        $config = (array) config('atutu.ads', []);
        $minBudget = max(1, (int) ($config['min_budget'] ?? 5000));
        $maxBudget = max($minBudget, (int) ($config['max_budget'] ?? 10000000));
        $minDays = max(1, (int) ($config['min_days'] ?? 1));
        $maxDays = max($minDays, (int) ($config['max_days'] ?? 90));
        $maxImageKb = max(64, (int) ($config['image_max_kb'] ?? 1024));

        $validated = $request->validate([
            'headline' => ['required', 'string', 'max:60'],
            'tagline' => ['nullable', 'string', 'max:100'],
            'link_url' => ['required', 'url:http,https', 'max:2048'],
            'target_location' => ['nullable', 'string', Rule::in(array_keys((array) ($config['locations'] ?? [])))],
            'target_audience' => ['required', 'string', Rule::in(array_keys((array) ($config['audiences'] ?? [])))],
            'budget' => ['required', 'integer', 'min:'.$minBudget, 'max:'.$maxBudget],
            'duration_days' => ['required', 'integer', 'min:'.$minDays, 'max:'.$maxDays],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.$maxImageKb],
        ]);

        $ad = $ads->create($request->user(), $validated, $request->file('image'));

        return response()->json([
            'ad' => (new AdCampaignResource($ad))->resolve($request),
            'wallet' => $wallets->summary($request->user()),
        ], 201);
    }

    public function show(
        Request $request,
        AdService $ads,
        WalletService $wallets,
        AdCampaign $ad,
    ): JsonResponse {
        if ($ad->user_id !== $request->user()->id) {
            abort(404);
        }

        $ads->settleExpired($request->user());

        return response()->json([
            'ad' => (new AdCampaignResource($ad->refresh()))->resolve($request),
            'wallet' => $wallets->summary($request->user()),
        ]);
    }

    public function cancel(
        Request $request,
        AdService $ads,
        WalletService $wallets,
        AdCampaign $ad,
    ): JsonResponse {
        if ($ad->user_id !== $request->user()->id) {
            abort(404);
        }

        $cancelled = $ads->cancel($ad);

        return response()->json([
            'ad' => (new AdCampaignResource($cancelled))->resolve($request),
            'wallet' => $wallets->summary($request->user()),
        ]);
    }

    public function pause(Request $request, AdService $ads, AdCampaign $ad): JsonResponse
    {
        if ($ad->user_id !== $request->user()->id) {
            abort(404);
        }

        $paused = $ads->pause($ad);

        return response()->json([
            'ad' => (new AdCampaignResource($paused))->resolve($request),
        ]);
    }

    public function resume(Request $request, AdService $ads, AdCampaign $ad): JsonResponse
    {
        if ($ad->user_id !== $request->user()->id) {
            abort(404);
        }

        $resumed = $ads->resume($ad);

        return response()->json([
            'ad' => (new AdCampaignResource($resumed))->resolve($request),
        ]);
    }

    public function stats(Request $request, AdCampaign $ad): JsonResponse
    {
        if ($ad->user_id !== $request->user()->id) {
            abort(404);
        }

        $days = max(1, min(60, (int) $request->integer('days', 14)));
        $from = now()->subDays($days - 1)->startOfDay();

        $rows = AdDailyMetric::query()
            ->where('ad_campaign_id', $ad->id)
            ->where('day', '>=', $from->toDateString())
            ->get()
            ->keyBy(fn (AdDailyMetric $metric) => $metric->day->toDateString());

        $series = [];

        for ($day = $from->copy(); $day->lte(now()); $day->addDay()) {
            $key = $day->toDateString();
            $metric = $rows->get($key);

            $series[] = [
                'day' => $key,
                'impressions' => (int) ($metric?->impressions ?? 0),
                'reach' => (int) ($metric?->reach ?? 0),
                'clicks' => (int) ($metric?->clicks ?? 0),
                'spend' => (int) ($metric?->spend ?? 0),
            ];
        }

        return response()->json([
            'ad' => (new AdCampaignResource($ad))->resolve($request),
            'series' => $series,
            'totals' => [
                'impressions' => (int) $ad->impressions_count,
                'reach' => (int) $ad->reach_count,
                'clicks' => (int) $ad->clicks_count,
                'spend' => (int) $ad->spent,
                'ctr' => $ad->engagementRate(),
            ],
        ]);
    }
}
