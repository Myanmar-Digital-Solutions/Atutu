<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\ProductReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MyReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $query = ProductReview::query()
            ->where('user_id', $request->user()->id)
            ->with('product')
            ->withCount('votes as helpful_count')
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $reviews = $query->limit($limit + 1)->get();
        $hasMore = $reviews->count() > $limit;

        $summary = ProductReview::query()
            ->where('user_id', $request->user()->id)
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->all();

        return response()->json([
            'data' => $reviews
                ->take($limit)
                ->map(fn (ProductReview $review) => [
                    'id' => $review->id,
                    'rating' => (int) $review->rating,
                    'comment' => $review->comment,
                    'images' => $review->images ?? [],
                    'status' => $review->status,
                    'verified_purchase' => (bool) $review->verified_purchase,
                    'helpful_count' => (int) ($review->helpful_count ?? 0),
                    'product' => $review->product === null ? null : [
                        'id' => $review->product->id,
                        'name' => $review->product->name,
                        'slug' => $review->product->slug,
                        'image_url' => $review->product->image_url,
                    ],
                    'created_at' => optional($review->created_at)->toIso8601String(),
                    'updated_at' => optional($review->updated_at)->toIso8601String(),
                ])
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'summary' => $summary,
        ]);
    }
}
