<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductReviewResource;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\ProductReviewVote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class ReviewController extends Controller
{
    public function index(Request $request, Product $product): JsonResponse
    {
        $this->assertVisible($product);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $query = $product->reviews()
            ->with('user')
            ->withCount('votes as helpful_count')
            ->where('status', ProductReview::STATUS_APPROVED);

        if (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $reviews = $query->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $reviews->count() > $limit;
        $reviews = $reviews->take($limit);

        $voted = ProductReviewVote::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('product_review_id', $reviews->pluck('id'))
            ->pluck('product_review_id')
            ->flip();

        $reviews->each(fn (ProductReview $review) => $review->setAttribute(
            'my_helpful',
            $voted->has($review->id),
        ));

        $summary = $this->summary($product);

        $myReview = ProductReview::query()
            ->with('user')
            ->withCount('votes as helpful_count')
            ->where('product_id', $product->id)
            ->where('user_id', $request->user()->id)
            ->first();

        $hasPurchased = $this->hasPurchased($request->user()->id, $product->id);

        return response()->json([
            'data' => ProductReviewResource::collection($reviews)->resolve($request),
            'has_more' => $hasMore,
            'rating_count' => $summary['count'],
            'average_rating' => $summary['average'],
            'rating_distribution' => $summary['distribution'],
            'my_review' => $myReview === null
                ? null
                : (new ProductReviewResource($myReview))->resolve($request),
            'has_purchased' => $hasPurchased,
            'can_review' => $hasPurchased,
            'review_moderation' => (bool) config('atutu.shop.review_moderation', false),
        ]);
    }

    public function store(Request $request, Product $product): JsonResponse
    {
        $this->assertVisible($product);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'images' => ['nullable', 'array', 'max:5'],
            'images.*' => ['string', 'max:500'],
        ]);

        if (! $this->hasPurchased($request->user()->id, $product->id)) {
            throw ValidationException::withMessages([
                'rating' => ['Only customers who have purchased this product can review it.'],
            ]);
        }

        $comment = trim((string) ($validated['comment'] ?? ''));
        $moderated = (bool) config('atutu.shop.review_moderation', false);

        $attributes = [
            'rating' => $validated['rating'],
            'comment' => $comment === '' ? null : $comment,
            'status' => $moderated ? ProductReview::STATUS_PENDING : ProductReview::STATUS_APPROVED,
            'verified_purchase' => true,
        ];

        if (array_key_exists('images', $validated)) {
            $attributes['images'] = $validated['images'] ?? [];
        }

        $review = ProductReview::query()->updateOrCreate(
            ['product_id' => $product->id, 'user_id' => $request->user()->id],
            $attributes,
        );

        $created = $review->wasRecentlyCreated;
        $review->load('user');

        $summary = $this->summary($product);

        return response()->json([
            ...(new ProductReviewResource($review))->resolve($request),
            'rating_count' => $summary['count'],
            'average_rating' => $summary['average'],
            'pending_moderation' => $review->status === ProductReview::STATUS_PENDING,
        ], $created ? 201 : 200);
    }

    public function destroy(Request $request, Product $product): Response
    {
        $this->assertVisible($product);

        $deleted = ProductReview::query()
            ->where('product_id', $product->id)
            ->where('user_id', $request->user()->id)
            ->delete();

        if ($deleted === 0) {
            abort(404);
        }

        return response()->noContent();
    }

    /**
     * @return array{count: int, average: float, distribution: array<int, int>}
     */
    private function summary(Product $product): array
    {
        $summary = ProductReview::query()
            ->where('product_id', $product->id)
            ->where('status', ProductReview::STATUS_APPROVED)
            ->selectRaw('COUNT(*) AS total, AVG(rating) AS average')
            ->first();

        $count = (int) ($summary->total ?? 0);

        $rows = ProductReview::query()
            ->where('product_id', $product->id)
            ->where('status', ProductReview::STATUS_APPROVED)
            ->selectRaw('rating, COUNT(*) AS total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $distribution = [];

        foreach ([5, 4, 3, 2, 1] as $rating) {
            $distribution[$rating] = (int) ($rows[$rating] ?? 0);
        }

        return [
            'count' => $count,
            'average' => $count > 0 ? round((float) $summary->average, 1) : 0.0,
            'distribution' => $distribution,
        ];
    }

    private function hasPurchased(int $userId, int $productId): bool
    {
        return OrderItem::query()
            ->where('product_id', $productId)
            ->whereHas('order', fn ($query) => $query
                ->where('user_id', $userId)
                ->where('payment_status', Order::PAYMENT_PAID)
                ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED]))
            ->exists();
    }

    private function assertVisible(Product $product): void
    {
        $product->loadMissing('vendor');

        if (! $product->is_active || ($product->vendor !== null && ! $product->vendor->isActive())) {
            abort(404);
        }
    }
}
