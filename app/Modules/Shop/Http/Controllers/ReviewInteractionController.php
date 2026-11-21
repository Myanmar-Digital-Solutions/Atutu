<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\ProductReviewReport;
use App\Modules\Shop\Models\ProductReviewVote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReviewInteractionController extends Controller
{
    public function markHelpful(Request $request, ProductReview $review): JsonResponse
    {
        $this->assertVisible($request, $review);
        $this->assertNotAuthor($request, $review, 'You cannot vote on your own review.');

        $vote = ProductReviewVote::query()->firstOrCreate([
            'product_review_id' => $review->id,
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'helpful' => true,
            'created' => $vote->wasRecentlyCreated,
            'helpful_count' => ProductReviewVote::query()->where('product_review_id', $review->id)->count(),
        ], $vote->wasRecentlyCreated ? 201 : 200);
    }

    public function unmarkHelpful(Request $request, ProductReview $review): JsonResponse
    {
        $this->assertVisible($request, $review);

        ProductReviewVote::query()
            ->where('product_review_id', $review->id)
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json([
            'helpful' => false,
            'helpful_count' => ProductReviewVote::query()->where('product_review_id', $review->id)->count(),
        ]);
    }

    public function report(Request $request, ProductReview $review): JsonResponse
    {
        $this->assertVisible($request, $review);
        $this->assertNotAuthor($request, $review, 'You cannot report your own review.');

        $validated = $request->validate([
            'reason' => ['required', Rule::in([
                ProductReviewReport::REASON_SPAM,
                ProductReviewReport::REASON_ABUSE,
                ProductReviewReport::REASON_OFF_TOPIC,
                ProductReviewReport::REASON_OTHER,
            ])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $report = ProductReviewReport::query()->firstOrCreate(
            [
                'product_review_id' => $review->id,
                'user_id' => $request->user()->id,
            ],
            [
                'reason' => $validated['reason'],
                'note' => $validated['note'] ?? null,
                'status' => ProductReviewReport::STATUS_PENDING,
            ],
        );

        return response()->json([
            'reported' => true,
            'created' => $report->wasRecentlyCreated,
            'status' => $report->status,
        ], $report->wasRecentlyCreated ? 201 : 200);
    }

    private function assertVisible(Request $request, ProductReview $review): void
    {
        if ($review->status !== ProductReview::STATUS_APPROVED
            && $review->user_id !== $request->user()->id) {
            abort(404);
        }
    }

    private function assertNotAuthor(Request $request, ProductReview $review, string $message): void
    {
        if ($review->user_id === $request->user()->id) {
            throw ValidationException::withMessages(['review' => [$message]]);
        }
    }
}
