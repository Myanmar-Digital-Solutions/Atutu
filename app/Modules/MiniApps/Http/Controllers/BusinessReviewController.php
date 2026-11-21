<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\BusinessReviewResource;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BusinessReviewController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $this->assertVisible($business);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'sort' => ['nullable', 'in:newest,highest,lowest'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 10);
        $page = (int) ($validated['page'] ?? 1);
        $sort = $validated['sort'] ?? 'newest';

        $query = $business->reviews()->with('user');

        if (isset($validated['rating'])) {
            $query->where('rating', (int) $validated['rating']);
        }

        $filteredTotal = (clone $query)->count();

        if (isset($validated['page'])) {
            $query->offset(($page - 1) * $limit);
        } elseif (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $query = match ($sort) {
            'highest' => $query->orderByDesc('rating')->orderByDesc('id'),
            'lowest' => $query->orderBy('rating')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        $reviews = $query->limit($limit + 1)->get();
        $hasMore = $reviews->count() > $limit;
        $reviews = $reviews->take($limit);

        $summary = $business->reviews()
            ->selectRaw('COUNT(*) AS total, AVG(rating) AS average')
            ->first();

        $counts = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        foreach ($business->reviews()->selectRaw('rating, COUNT(*) AS total')->groupBy('rating')->pluck('total', 'rating') as $rating => $total) {
            $rating = (int) $rating;
            if (isset($counts[$rating])) {
                $counts[$rating] = (int) $total;
            }
        }

        $myReview = BusinessReview::query()
            ->with('user')
            ->where('business_id', $business->id)
            ->where('user_id', $request->user()->id)
            ->first();

        return response()->json([
            'data' => BusinessReviewResource::collection($reviews)->resolve($request),
            'has_more' => $hasMore,
            'page' => $page,
            'filtered_count' => $filteredTotal,
            'rating' => isset($validated['rating']) ? (int) $validated['rating'] : null,
            'sort' => $sort,
            'rating_count' => (int) ($summary->total ?? 0),
            'average_rating' => $summary !== null && (int) $summary->total > 0
                ? round((float) $summary->average, 1)
                : 0.0,
            'rating_breakdown' => $counts,
            'my_review' => $myReview === null
                ? null
                : (new BusinessReviewResource($myReview))->resolve($request),
        ]);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $this->assertVisible($business);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $comment = trim((string) ($validated['comment'] ?? ''));

        $review = BusinessReview::query()->updateOrCreate(
            ['business_id' => $business->id, 'user_id' => $request->user()->id],
            ['rating' => $validated['rating'], 'comment' => $comment === '' ? null : $comment],
        );

        $created = $review->wasRecentlyCreated;
        $review->load('user');

        $summary = $business->reviews()
            ->selectRaw('COUNT(*) AS total, AVG(rating) AS average')
            ->first();

        return response()->json([
            ...(new BusinessReviewResource($review))->resolve($request),
            'rating_count' => (int) ($summary->total ?? 0),
            'average_rating' => $summary !== null && (int) $summary->total > 0
                ? round((float) $summary->average, 1)
                : 0.0,
        ], $created ? 201 : 200);
    }

    public function destroy(Request $request, Business $business): Response
    {
        $this->assertVisible($business);

        $deleted = BusinessReview::query()
            ->where('business_id', $business->id)
            ->where('user_id', $request->user()->id)
            ->delete();

        if ($deleted === 0) {
            abort(404);
        }

        return response()->noContent();
    }

    private function assertVisible(Business $business): void
    {
        if (! $business->is_active || $business->trashed()) {
            abort(404);
        }
    }
}
