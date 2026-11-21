<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Events\HireRequestUpdated;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HireReviewService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly HireTimeline $timeline,
        private readonly HireRequestProjector $projector,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{review: HireReview, professional: array<string, mixed>, request: HireServiceRequest}
     */
    public function create(User $customer, HireInvoice $invoice, array $attributes): array
    {
        if ($invoice->customer_id !== $customer->id) {
            abort(403);
        }

        if (! $invoice->isPaid()) {
            throw ValidationException::withMessages([
                'invoice_id' => ['You can review a settlement once it is paid.'],
            ]);
        }

        $paidAt = $invoice->paid_at ?? $invoice->professional_received_at;

        if ($paidAt !== null && $paidAt->lt(now()->subDays($this->reviewWindowDays()))) {
            throw ValidationException::withMessages([
                'invoice_id' => ['The review window for this settlement has closed.'],
            ]);
        }

        if (HireReview::query()->where('invoice_id', $invoice->id)->exists()) {
            throw ValidationException::withMessages([
                'invoice_id' => ['You already reviewed this settlement.'],
            ]);
        }

        $tags = array_values(array_unique(array_slice((array) ($attributes['tags'] ?? []), 0, 6)));
        $dimensions = $attributes['dimensions'] ?? null;

        $review = DB::transaction(function () use ($customer, $invoice, $attributes, $tags, $dimensions): HireReview {
            $session = $invoice->sessions()->orderBy('sequence')->first();

            $review = HireReview::query()->create([
                'service_request_id' => $invoice->service_request_id,
                'invoice_id' => $invoice->id,
                'session_id' => $session?->id,
                'customer_id' => $customer->id,
                'professional_id' => $invoice->professional_id,
                'reviewer_role' => HireReview::ROLE_CUSTOMER,
                'rating' => (int) $attributes['rating'],
                'comment' => $attributes['comment'] ?? null,
                'tags' => $tags === [] ? null : $tags,
                'dimensions' => is_array($dimensions) ? $dimensions : null,
                'is_public' => true,
            ]);

            $profile = HireProfile::query()
                ->where('user_id', $invoice->professional_id)
                ->lockForUpdate()
                ->first();

            if ($profile !== null) {
                $stats = HireReview::query()
                    ->where('professional_id', $invoice->professional_id)
                    ->whereNull('hidden_at')
                    ->selectRaw('COUNT(*) AS total, AVG(rating) AS average')
                    ->first();

                $profile->forceFill([
                    'rating_avg' => round((float) ($stats->average ?? $review->rating), 2),
                    'ratings_count' => (int) ($stats->total ?? 1),
                ])->save();
            }

            $this->timeline->record(
                $invoice->serviceRequest,
                $customer,
                HireRequestEvent::TYPE_REVIEW_RECEIVED,
                'Customer rated the settlement '.$attributes['rating'].'/5.',
                ['rating' => (int) $attributes['rating'], 'review_id' => $review->id],
            );

            $this->projector->recompute($invoice->serviceRequest);

            return $review;
        });

        $invoice = $invoice->refresh()->load(['serviceRequest', 'professional']);
        $review = $review->refresh()->load(['customer', 'invoice', 'session']);
        $professionalProfile = HireProfile::query()->where('user_id', $invoice->professional_id)->first();

        if ($invoice->professional_id !== null) {
            $this->notifications->notify(
                (int) $invoice->professional_id,
                'hire.review_received',
                'New HireMe! review',
                'You received '.$attributes['rating'].'/5 for '.($invoice->serviceRequest?->title ?? 'a job').'.',
                [
                    'service_request_id' => $invoice->service_request_id,
                    'invoice_id' => $invoice->id,
                    'review_id' => $review->id,
                ],
            );
        }

        $this->broadcastSafely(new HireRequestUpdated($invoice->serviceRequest->refresh(), 'review.received'));

        return [
            'review' => $review,
            'professional' => [
                'id' => $invoice->professional_id,
                'rating_avg' => (float) ($professionalProfile?->rating_avg ?? $review->rating),
                'ratings_count' => (int) ($professionalProfile?->ratings_count ?? 1),
                'distribution' => $this->distributionFor((int) $invoice->professional_id),
            ],
            'request' => $invoice->serviceRequest,
        ];
    }

    /**
     * Paid invoices the customer still owes a rating for inside the review window.
     *
     * @return Collection<int, HireInvoice>
     */
    public function pendingFor(User $customer): Collection
    {
        return HireInvoice::query()
            ->with(['serviceRequest', 'professional', 'sessions', 'review'])
            ->where('customer_id', $customer->id)
            ->where('status', HireInvoice::STATUS_PAID)
            ->whereNotNull('paid_at')
            ->where('paid_at', '>=', now()->subDays($this->reviewWindowDays()))
            ->whereDoesntHave('review')
            ->orderBy('paid_at')
            ->get();
    }

    public function pendingCount(User $customer): int
    {
        return HireInvoice::query()
            ->where('customer_id', $customer->id)
            ->where('status', HireInvoice::STATUS_PAID)
            ->whereNotNull('paid_at')
            ->where('paid_at', '>=', now()->subDays($this->reviewWindowDays()))
            ->whereDoesntHave('review')
            ->count();
    }

    public function ratingRequired(): bool
    {
        return (bool) config('atutu.hire_me.rating_required', true);
    }

    public function assertCanStartNewJob(User $customer, string $action = 'starting a new one'): void
    {
        if (! $this->ratingRequired()) {
            return;
        }

        $pending = $this->pendingFor($customer)->first();

        if ($pending === null) {
            return;
        }

        $code = $pending->serviceRequest?->code ?? $pending->number;

        throw ValidationException::withMessages([
            'rating' => ['Rate your completed HireMe! job '.$code.' before '.$action.'.'],
        ]);
    }

    public function reviewWindowDays(): int
    {
        return max(1, (int) config('atutu.hire_me.review_window_days', 30));
    }

    public function reply(User $professional, HireReview $review, string $comment): HireReview
    {
        if ($review->professional_id !== $professional->id) {
            abort(403);
        }

        if ($review->professional_reply !== null) {
            throw ValidationException::withMessages([
                'comment' => ['You already replied to this review.'],
            ]);
        }

        $review->forceFill([
            'professional_reply' => $comment,
            'replied_at' => now(),
        ])->save();

        $this->timeline->record(
            $review->serviceRequest,
            $professional,
            HireRequestEvent::TYPE_REVIEW_REPLIED,
            $professional->displayName().' replied to a review.',
            ['review_id' => $review->id],
        );

        $this->notifications->notify(
            (int) $review->customer_id,
            'hire.review_replied',
            'HireMe! professional replied',
            $professional->displayName().' replied to your review.',
            ['review_id' => $review->id],
        );

        return $review->refresh();
    }

    public function hide(User $actor, HireReview $review, string $reason): HireReview
    {
        if (! $actor->isAdmin()) {
            abort(403);
        }

        if ($review->isHidden()) {
            throw ValidationException::withMessages([
                'review' => ['This review is already hidden.'],
            ]);
        }

        $review = DB::transaction(function () use ($actor, $review, $reason): HireReview {
            $review->forceFill([
                'hidden_at' => now(),
                'hidden_by' => $actor->id,
                'is_public' => false,
            ])->save();

            $this->recomputeProfileRating((int) $review->professional_id);

            $serviceRequest = $review->serviceRequest;

            if ($serviceRequest !== null) {
                $this->timeline->record(
                    $serviceRequest,
                    $actor,
                    HireRequestEvent::TYPE_REVIEW_HIDDEN,
                    'Support hid a review: '.$reason,
                    ['review_id' => $review->id],
                );

                $this->projector->recompute($serviceRequest);
            }

            return $review->refresh();
        });

        $this->notifications->notify(
            (int) $review->professional_id,
            'hire.review_hidden',
            'HireMe! review hidden',
            'A review on your profile was hidden by support: '.$reason,
            ['review_id' => $review->id, 'service_request_id' => $review->service_request_id],
        );

        return $review;
    }

    public function unhide(User $actor, HireReview $review): HireReview
    {
        if (! $actor->isAdmin()) {
            abort(403);
        }

        if (! $review->isHidden()) {
            throw ValidationException::withMessages([
                'review' => ['This review is not hidden.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $review): HireReview {
            $review->forceFill([
                'hidden_at' => null,
                'hidden_by' => null,
                'is_public' => true,
            ])->save();

            $this->recomputeProfileRating((int) $review->professional_id);

            $serviceRequest = $review->serviceRequest;

            if ($serviceRequest !== null) {
                $this->timeline->record(
                    $serviceRequest,
                    $actor,
                    HireRequestEvent::TYPE_REVIEW_UNHIDDEN,
                    'Support restored a hidden review.',
                    ['review_id' => $review->id],
                );

                $this->projector->recompute($serviceRequest);
            }

            $this->notifications->notify(
                (int) $review->professional_id,
                'hire.review_unhidden',
                'HireMe! review restored',
                'A review on your HireMe! profile was restored by support.',
                ['review_id' => $review->id, 'service_request_id' => $review->service_request_id],
            );

            return $review->refresh();
        });
    }

    private function recomputeProfileRating(int $professionalId): void
    {
        $profile = HireProfile::query()
            ->where('user_id', $professionalId)
            ->lockForUpdate()
            ->first();

        if ($profile === null) {
            return;
        }

        $stats = HireReview::query()
            ->where('professional_id', $professionalId)
            ->whereNull('hidden_at')
            ->selectRaw('COUNT(*) AS total, AVG(rating) AS average')
            ->first();

        $profile->forceFill([
            'rating_avg' => round((float) ($stats->average ?? 0), 2),
            'ratings_count' => (int) ($stats->total ?? 0),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, HireReview>
     */
    public function listForProfile(HireProfile $profile, array $filters): Collection
    {
        $query = HireReview::query()
            ->where('professional_id', $profile->user_id)
            ->where('is_public', true)
            ->whereNull('hidden_at')
            ->with(['customer', 'invoice', 'session'])
            ->orderByDesc('id');

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        $limit = min(100, max(1, (int) ($filters['limit'] ?? 20)));

        return $query->limit($limit)->get();
    }

    /**
     * @return array<string, int>
     */
    public function distributionFor(int $professionalId): array
    {
        $rows = HireReview::query()
            ->where('professional_id', $professionalId)
            ->whereNull('hidden_at')
            ->selectRaw('rating, COUNT(*) AS total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $distribution = [];

        for ($rating = 5; $rating >= 1; $rating--) {
            $distribution[(string) $rating] = (int) ($rows[$rating] ?? 0);
        }

        return $distribution;
    }
}
