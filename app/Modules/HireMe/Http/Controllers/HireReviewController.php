<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\HireMe\Http\Resources\HireInvoiceResource;
use App\Modules\HireMe\Http\Resources\HireRequestResource;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\HireMe\Services\HireReviewService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HireReviewController extends Controller
{
    public function index(Request $request, HireProfile $profile, HireReviewService $service): JsonResponse
    {
        abort_if(! $profile->isApproved() && $profile->user_id !== $request->user()->id, 404);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $reviews = $service->listForProfile($profile, $validated);

        return response()->json([
            'data' => $reviews
                ->map(fn (HireReview $review) => $this->reviewPayload($review))
                ->values()
                ->all(),
            'meta' => [
                'rating_avg' => (float) $profile->rating_avg,
                'ratings_count' => (int) $profile->ratings_count,
                'distribution' => $service->distributionFor((int) $profile->user_id),
                'next_before_id' => $reviews->count() === (int) ($validated['limit'] ?? 20)
                    ? $reviews->last()?->id
                    : null,
            ],
        ]);
    }

    public function pending(Request $request, HireReviewService $service): JsonResponse
    {
        $invoices = $service->pendingFor($request->user());

        return response()->json([
            'data' => $invoices
                ->map(fn (HireInvoice $invoice) => (new HireInvoiceResource($invoice))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'count' => $invoices->count(),
                'review_window_days' => $service->reviewWindowDays(),
            ],
        ]);
    }

    public function storeStandalone(Request $request, HireReviewService $service): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => ['required', 'integer', 'exists:hire_invoices,id'],
        ]);

        $invoice = HireInvoice::query()->findOrFail((int) $validated['invoice_id']);

        return $this->storeFromInvoice($request, $invoice, $service);
    }

    public function storeFromInvoice(Request $request, HireInvoice $invoice, HireReviewService $service): JsonResponse
    {
        $allowedTags = collect((array) config('atutu.hire_me.review_tags', []))
            ->flatten()
            ->unique()
            ->values()
            ->all();

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'tags' => ['nullable', 'array', 'max:6'],
            'tags.*' => ['string', 'in:'.implode(',', $allowedTags)],
            'dimensions' => ['nullable', 'array'],
            'dimensions.quality' => ['nullable', 'integer', 'min:1', 'max:5'],
            'dimensions.communication' => ['nullable', 'integer', 'min:1', 'max:5'],
            'dimensions.value' => ['nullable', 'integer', 'min:1', 'max:5'],
        ]);

        $result = $service->create($request->user(), $invoice, $validated);

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $result['review']->professional_id)->first(),
        );

        return response()->json([
            'data' => [
                'review' => $this->reviewPayload($result['review']),
                'professional' => $result['professional'],
                'request' => $result['request'] === null
                    ? null
                    : (new HireRequestResource($result['request']->refresh()->load([
                        'customer',
                        'professional',
                        'profile.user',
                        'invoice',
                        'review',
                    ])))->resolve($request),
            ],
        ], 201);
    }

    public function reply(Request $request, HireReview $review, HireReviewService $service): JsonResponse
    {
        $validated = $request->validate([
            'comment' => ['required', 'string', 'max:1000'],
        ]);

        $review = $service->reply($request->user(), $review, $validated['comment']);

        return response()->json([
            'data' => $this->reviewPayload($review),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewPayload(HireReview $review): array
    {
        return [
            'id' => $review->id,
            'service_request_id' => $review->service_request_id,
            'invoice_id' => $review->invoice_id,
            'session_id' => $review->session_id,
            'rating' => (int) $review->rating,
            'comment' => $review->comment,
            'tags' => $review->tags ?? [],
            'dimensions' => $review->dimensions ?? [],
            'professional_reply' => $review->professional_reply,
            'replied_at' => optional($review->replied_at)->toIso8601String(),
            'is_public' => (bool) $review->is_public,
            'customer' => $review->relationLoaded('customer') && $review->customer !== null
                ? [
                    'id' => $review->customer->id,
                    'name' => $review->customer->displayName(),
                    'avatar_url' => $review->customer->avatar_url,
                ]
                : null,
            'session' => $review->relationLoaded('session') && $review->session !== null
                ? [
                    'id' => $review->session->id,
                    'sequence' => (int) $review->session->sequence,
                ]
                : null,
            'created_at' => optional($review->created_at)->toIso8601String(),
        ];
    }
}
