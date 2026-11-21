<?php

namespace App\Modules\MarketPrices\Http\Controllers;

use App\Modules\MarketPrices\Models\MarketPriceAlert;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MarketPriceAlertController extends Controller
{
    public function __construct(private readonly MarketPriceService $prices) {}

    public function index(Request $request): JsonResponse
    {
        $alerts = $this->prices->alertsFor($request->user());

        return response()->json([
            'data' => $alerts->map(fn (MarketPriceAlert $alert) => $this->payload($alert))->values()->all(),
            'count' => $alerts->count(),
            'alerts_enabled' => (bool) config('market_prices.alerts_enabled', true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'item' => ['required', 'string', 'max:80'],
            'region' => ['nullable', 'string'],
            'direction' => ['nullable', Rule::in([
                MarketPriceAlert::DIRECTION_ANY,
                MarketPriceAlert::DIRECTION_UP,
                MarketPriceAlert::DIRECTION_DOWN,
            ])],
            'threshold_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $item = MarketPriceItem::query()->active()->where('slug', $validated['item'])->firstOrFail();

        $region = $validated['region'] ?? MarketPriceAlert::REGION_ALL;
        abort_unless(
            $region === MarketPriceAlert::REGION_ALL
            || collect($this->prices->regions())->contains(fn (array $row) => $row['key'] === $region),
            422,
            'Unknown region.',
        );

        $alert = $this->prices->saveAlert($request->user(), $item, $validated);
        $latest = $this->prices->latestMap([$item->id], $this->prices->resolveRegion(
            $region === MarketPriceAlert::REGION_ALL ? null : $region,
        ))[$item->id] ?? null;

        return response()->json([
            'alert' => $this->payload($alert, $latest),
            'message' => 'Price alert saved.',
        ], 201);
    }

    public function destroy(Request $request, MarketPriceAlert $alert): JsonResponse
    {
        abort_unless((int) $alert->user_id === (int) $request->user()->id, 404);

        $alert->delete();

        return response()->json(['message' => 'Price alert removed.']);
    }

    /**
     * @param  array<string, mixed>|null  $latest
     * @return array<string, mixed>
     */
    private function payload(MarketPriceAlert $alert, ?array $latest = null): array
    {
        $item = $alert->relationLoaded('item') ? $alert->item : $alert->item()->with('category')->first();
        $category = $item?->category;

        return [
            'id' => $alert->id,
            'region' => $alert->region,
            'region_name' => $alert->getAttribute('region_name') ?? ($alert->region === 'all'
                ? 'All regions'
                : $this->prices->region($alert->region)['name']),
            'direction' => $alert->direction,
            'threshold_percent' => (int) $alert->threshold_percent,
            'is_active' => (bool) $alert->is_active,
            'current_price' => $latest['price'] ?? $alert->getAttribute('current_price'),
            'current_change_percent' => $latest['change_percent'] ?? $alert->getAttribute('current_change_percent'),
            'updated_on' => $latest['updated_on'] ?? $alert->getAttribute('updated_on'),
            'last_notified_at' => $alert->last_notified_at?->toIso8601String(),
            'item' => $item === null ? null : [
                'id' => $item->id,
                'slug' => $item->slug,
                'name' => $item->name,
                'name_mm' => $item->name_myanmar,
                'unit' => $item->unit,
                'unit_mm' => $item->unit_myanmar,
                'image_url' => $item->image_url,
                'category' => $category === null ? null : [
                    'key' => $category->slug,
                    'label' => $category->name,
                    'label_mm' => $category->name_myanmar,
                ],
            ],
            'currency' => $this->prices->currency(),
        ];
    }
}
