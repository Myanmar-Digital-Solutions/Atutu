<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\ShopRecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ShopRecommendationController extends Controller
{
    public function __construct(private readonly ShopRecommendationService $recommendations) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);

        $limit = (int) ($validated['limit'] ?? 8);
        $user = $request->user();

        return response()->json([
            'for_you' => $this->resourceList($this->recommendations->forYou($user, $limit), $request),
            'buy_again' => $this->resourceList($this->recommendations->buyAgain($user, $limit), $request),
        ]);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return list<array<string, mixed>>
     */
    private function resourceList(Collection $products, Request $request): array
    {
        return $products
            ->map(fn (Product $product) => (new ProductResource($product))->resolve($request))
            ->values()
            ->all();
    }
}
