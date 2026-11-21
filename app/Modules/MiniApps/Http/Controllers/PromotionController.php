<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\PromotionResource;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PromotionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => ['nullable', 'integer', 'min:1'],
            'category' => ['nullable', Rule::in(Business::CATEGORIES)],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(['newest', 'ending'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $query = Promotion::query()->visible()->with('business');

        if (isset($validated['business_id'])) {
            $query->where('business_id', $validated['business_id']);
        }

        if (isset($validated['category'])) {
            $query->whereHas('business', fn ($query) => $query
                ->where('category', $validated['category'])
                ->where('is_active', true)
                ->whereNull('deleted_at'));
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function ($query) use ($term): void {
                $query->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('code', 'like', $term)
                    ->orWhereHas('business', fn ($query) => $query->where('name', 'like', $term));
            });
        }

        if (($validated['sort'] ?? 'newest') === 'ending') {
            $query->orderByRaw('ends_at IS NULL')->orderBy('ends_at')->orderByDesc('id');
        } else {
            $query->orderByDesc('id');
        }

        $promotions = $query->limit($limit)->get();

        return response()->json([
            'data' => $promotions
                ->map(fn (Promotion $promotion) => (new PromotionResource($promotion))->resolve($request))
                ->values()
                ->all(),
        ]);
    }
}
