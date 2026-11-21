<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeReviewResource;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeReview;
use App\Modules\Trade\Services\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeReviewController extends Controller
{
    public function __construct(private readonly ReviewService $reviews) {}

    public function index(Request $request, int $organization): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $paginator = $this->reviews->forOrganization($organization, (int) ($validated['limit'] ?? 20));

        return response()->json([
            'data' => TradeReviewResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'quality_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'communication_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'shipping_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'service_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'body' => ['nullable', 'string', 'max:4000'],
        ]);

        $review = $this->reviews->create($request->user(), $order, $validated);

        return response()->json([
            'data' => (new TradeReviewResource($review->load(['reviewer', 'reviewerOrg', 'revieweeOrg'])))->resolve($request),
        ], 201);
    }

    public function hide(Request $request, TradeReview $review): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $review = $this->reviews->hide($request->user(), $review, $validated['reason'] ?? null);

        return response()->json([
            'data' => (new TradeReviewResource($review->load(['reviewer', 'reviewerOrg', 'revieweeOrg'])))->resolve($request),
        ]);
    }

    public function reply(Request $request, TradeReview $review): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
        ]);

        $review = $this->reviews->reply($request->user(), $review, $validated['body']);

        return response()->json([
            'data' => (new TradeReviewResource($review->load(['reviewer', 'reviewerOrg', 'revieweeOrg', 'replier'])))->resolve($request),
        ]);
    }
}
