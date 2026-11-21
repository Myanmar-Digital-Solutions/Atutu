<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\PointBid\Http\Resources\PointBidReviewResource;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Models\PointBidReview;
use App\Modules\PointBid\Services\ReviewService;
use App\Modules\PointBid\Services\TrustScoreService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Deal reviews. Published reviews show on the reviewee's profile; a party to a
 * sale can always read both sides of their own deal through the transaction.
 */
class PointBidReviewController extends Controller
{
    public function __construct(
        private readonly ReviewService $reviews,
        private readonly TrustScoreService $trust,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'transaction_id' => ['nullable', 'integer', 'min:1'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'visibility' => ['nullable', Rule::in(PointBidReview::VISIBILITIES)],
            'mine' => ['nullable', Rule::in(['written', 'received'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();

        $query = PointBidReview::query()
            ->with(['reviewer', 'reviewee'])
            ->when(
                ! $viewer->isAdmin(),
                fn (Builder $query) => $query->where(fn (Builder $scope) => $scope
                    ->where('visibility', PointBidReview::VISIBILITY_PUBLISHED)
                    ->orWhere('reviewer_id', $viewer->id)),
            )
            ->when(
                isset($validated['user_id']),
                fn (Builder $query) => $query->where('reviewee_id', (int) $validated['user_id']),
            )
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->when(
                isset($validated['transaction_id']),
                fn (Builder $query) => $query->where('pointbid_private_transaction_id', (int) $validated['transaction_id']),
            )
            ->when(
                isset($validated['rating']),
                fn (Builder $query) => $query->where('rating', (int) $validated['rating']),
            )
            ->when(
                isset($validated['visibility']),
                fn (Builder $query) => $query->where('visibility', $validated['visibility']),
            )
            ->when(
                ($validated['mine'] ?? null) === 'written',
                fn (Builder $query) => $query->where('reviewer_id', $viewer->id),
            )
            ->when(
                ($validated['mine'] ?? null) === 'received',
                fn (Builder $query) => $query->where('reviewee_id', $viewer->id),
            )
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return response()->json([
            'data' => PointBidReviewResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function forTransaction(Request $request, PointBidPrivateTransaction $transaction): JsonResponse
    {
        $this->authorizeParticipant($request->user(), $transaction);

        $reviews = PointBidReview::query()
            ->with(['reviewer', 'reviewee'])
            ->where('pointbid_private_transaction_id', $transaction->id)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => PointBidReviewResource::collection($reviews)->resolve($request),
            'meta' => [
                'can_review' => $this->canReview($request->user(), $transaction, $reviews),
                'review_deadline' => optional($this->reviews->deadlineFor($transaction))->toIso8601String(),
            ],
        ]);
    }

    public function store(
        Request $request,
        PointBidPrivateTransaction $transaction,
    ): JsonResponse {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:'.PointBidReview::MIN_RATING, 'max:'.PointBidReview::MAX_RATING],
            'comment' => [
                'nullable',
                'string',
                'min:'.max(1, (int) config('atutu.pointbid.review_comment_min', 10)),
                'max:'.max(10, (int) config('atutu.pointbid.review_comment_max', 2000)),
            ],
        ]);

        $review = $this->reviews->store($request->user(), $transaction, $validated);

        return response()->json([
            'data' => (new PointBidReviewResource($review))->resolve($request),
        ], 201);
    }

    public function update(Request $request, PointBidReview $review): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:'.PointBidReview::MIN_RATING, 'max:'.PointBidReview::MAX_RATING],
            'comment' => [
                'nullable',
                'string',
                'min:'.max(1, (int) config('atutu.pointbid.review_comment_min', 10)),
                'max:'.max(10, (int) config('atutu.pointbid.review_comment_max', 2000)),
            ],
        ]);

        $review = $this->reviews->update($request->user(), $review, $validated);

        return response()->json([
            'data' => (new PointBidReviewResource($review))->resolve($request),
        ]);
    }

    public function destroy(Request $request, PointBidReview $review): JsonResponse
    {
        $this->reviews->withdraw($request->user(), $review);

        return response()->json([
            'data' => ['deleted' => true, 'id' => (int) $review->id],
        ]);
    }

    public function trust(Request $request, User $user): JsonResponse
    {
        return response()->json([
            'data' => $this->trust->payload($user) + [
                'name' => $user->displayName(),
                'username' => $user->username,
            ],
        ]);
    }

    public function visibility(Request $request, PointBidReview $review): JsonResponse
    {
        $viewer = $request->user();

        abort_unless($viewer->isAdmin(), 403);

        $validated = $request->validate([
            'visibility' => ['required', Rule::in(PointBidReview::VISIBILITIES)],
        ]);

        $review = $this->reviews->setVisibility($review, (string) $validated['visibility'], $viewer);

        return response()->json([
            'data' => (new PointBidReviewResource($review))->resolve($request),
        ]);
    }

    private function authorizeParticipant(User $viewer, PointBidPrivateTransaction $transaction): void
    {
        if (! $transaction->isParticipant($viewer) && ! $viewer->isAdmin()) {
            abort(403);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PointBidReview>  $reviews
     */
    private function canReview(User $viewer, PointBidPrivateTransaction $transaction, Collection $reviews): bool
    {
        return $transaction->isConfirmed()
            && $transaction->isParticipant($viewer)
            && $this->reviews->windowOpens($transaction)
            && ! $reviews->contains(fn (PointBidReview $review) => (int) $review->reviewer_id === (int) $viewer->id);
    }
}
