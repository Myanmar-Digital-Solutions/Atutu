<?php

namespace App\Modules\MarketPrices\Http\Controllers;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MarketPriceController extends Controller
{
    public function __construct(private readonly MarketPriceService $prices) {}

    public function meta(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'region' => ['nullable', 'string', Rule::in($this->regionKeys())],
        ]);

        return response()->json($this->prices->meta($this->optionalUser($request), $validated['region'] ?? null));
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', 'string', 'max:40'],
            'region' => ['nullable', 'string', Rule::in($this->regionKeys())],
            'sort' => ['nullable', 'string', Rule::in(['featured', 'name', 'price_low', 'price_high', 'change', 'updated'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($this->prices->paginateItems($validated));
    }

    public function show(Request $request, string $item): JsonResponse
    {
        $validated = $request->validate([
            'region' => ['nullable', 'string', Rule::in($this->regionKeys())],
            'days' => ['nullable', 'integer', 'min:7', 'max:'.(int) config('market_prices.max_history_days', 365)],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('market_prices.max_nearby_radius_km', 50)],
        ]);

        $model = MarketPriceItem::query()
            ->active()
            ->with('category')
            ->where('slug', $item)
            ->firstOrFail();

        return response()->json($this->prices->itemDetail($model, [
            ...$validated,
            'user' => $this->optionalUser($request),
        ]));
    }

    public function history(Request $request, string $item): JsonResponse
    {
        $validated = $request->validate([
            'region' => ['nullable', 'string', Rule::in($this->regionKeys())],
            'days' => ['nullable', 'integer', 'min:7', 'max:'.(int) config('market_prices.max_history_days', 365)],
        ]);

        $model = MarketPriceItem::query()
            ->active()
            ->with('category')
            ->where('slug', $item)
            ->firstOrFail();

        return response()->json($this->prices->itemHistory(
            $model,
            $validated['region'] ?? null,
            isset($validated['days']) ? (int) $validated['days'] : null,
        ));
    }

    public function nearby(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('market_prices.max_nearby_radius_km', 50)],
            'item' => ['nullable', 'string', 'max:80'],
        ]);

        $item = null;

        if (! empty($validated['item'])) {
            $item = MarketPriceItem::query()->active()->where('slug', $validated['item'])->first();
            abort_if($item === null, 404, 'Item not found.');
        }

        return response()->json($this->prices->nearby(
            (float) $validated['latitude'],
            (float) $validated['longitude'],
            isset($validated['radius_km']) ? (int) $validated['radius_km'] : null,
            $item,
        ));
    }

    /**
     * @return list<string>
     */
    private function regionKeys(): array
    {
        return array_map(fn (array $region) => $region['key'], $this->prices->regions());
    }

    private function optionalUser(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User ? $user : null;
    }
}
