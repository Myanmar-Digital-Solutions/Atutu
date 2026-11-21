<?php

namespace App\Modules\PointBid\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Models\PointBidReview;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Deal reviews between the two parties of a settled PointBid sale. Only the
 * counterparty is scored; the reviewer owns the text and may withdraw it.
 */
class ReviewService
{
    public function __construct(
        private readonly TrustScoreService $trust,
        private readonly NotificationService $notifications,
        private readonly PointBidAuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function store(User $reviewer, PointBidPrivateTransaction $transaction, array $attributes): PointBidReview
    {
        if (! $transaction->isConfirmed()) {
            throw ValidationException::withMessages([
                'transaction' => ['Only completed deals can be reviewed.'],
            ]);
        }

        if (! $transaction->isParticipant($reviewer)) {
            abort(403);
        }

        if ($this->windowClosed($transaction)) {
            throw ValidationException::withMessages([
                'transaction' => ['The review window for this deal closed '.(int) config('atutu.pointbid.review_window_days', 30).' days after it settled.'],
            ]);
        }

        if (PointBidReview::query()
            ->where('pointbid_private_transaction_id', $transaction->id)
            ->where('reviewer_id', $reviewer->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'rating' => ['You already reviewed this deal.'],
            ]);
        }

        $isSeller = (int) $reviewer->id === (int) $transaction->seller_id;

        $review = PointBidReview::query()->create([
            'pointbid_private_transaction_id' => $transaction->id,
            'marketplace_listing_id' => $transaction->marketplace_listing_id,
            'reviewer_id' => $reviewer->id,
            'reviewee_id' => $isSeller ? $transaction->buyer_id : $transaction->seller_id,
            'reviewer_role' => $isSeller ? PointBidReview::ROLE_SELLER : PointBidReview::ROLE_BUYER,
            'rating' => (int) $attributes['rating'],
            'comment' => $this->comment($attributes['comment'] ?? null),
            'visibility' => PointBidReview::VISIBILITY_PUBLISHED,
        ]);

        $this->refresh($review);
        $this->notify($review);

        $this->audit->log($reviewer, 'pointbid.review_created', $review, [
            'pointbid_private_transaction_id' => (int) $transaction->id,
            'reviewee_id' => (int) $review->reviewee_id,
            'rating' => (int) $review->rating,
        ]);

        return $review->load(['reviewer', 'reviewee', 'listing']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $reviewer, PointBidReview $review, array $attributes): PointBidReview
    {
        if (! $review->isOpenTo($reviewer)) {
            abort(403);
        }

        $review->forceFill([
            'rating' => (int) ($attributes['rating'] ?? $review->rating),
            'comment' => array_key_exists('comment', $attributes)
                ? $this->comment($attributes['comment'])
                : $review->comment,
        ])->save();

        $this->refresh($review);

        $this->audit->log($reviewer, 'pointbid.review_updated', $review, [
            'rating' => (int) $review->rating,
        ]);

        return $review->load(['reviewer', 'reviewee', 'listing']);
    }

    public function withdraw(User $reviewer, PointBidReview $review): void
    {
        if (! $review->isOpenTo($reviewer)) {
            abort(403);
        }

        $reviewerIds = [(int) $review->reviewer_id, (int) $review->reviewee_id];
        $review->delete();

        foreach ($reviewerIds as $userId) {
            $user = User::query()->find($userId);

            if ($user !== null) {
                $this->trust->recalculate($user);
            }
        }

        $this->audit->log($reviewer, 'pointbid.review_withdrawn', null, [
            'pointbid_review_id' => (int) $review->id,
            'pointbid_private_transaction_id' => (int) $review->pointbid_private_transaction_id,
        ]);
    }

    public function setVisibility(PointBidReview $review, string $visibility, User $moderator): PointBidReview
    {
        $review->forceFill([
            'visibility' => $visibility,
            'hidden_by' => $visibility === PointBidReview::VISIBILITY_HIDDEN ? $moderator->id : null,
            'hidden_at' => $visibility === PointBidReview::VISIBILITY_HIDDEN ? now() : null,
        ])->save();

        $this->refresh($review);

        $this->audit->log($moderator, 'pointbid.review_visibility', $review, [
            'visibility' => $visibility,
        ]);

        return $review;
    }

    public function windowOpens(PointBidPrivateTransaction $transaction): bool
    {
        return ! $this->windowClosed($transaction);
    }

    public function deadlineFor(PointBidPrivateTransaction $transaction): ?Carbon
    {
        $settledAt = $transaction->confirmed_at;

        return $settledAt === null
            ? null
            : $settledAt->copy()->addDays(max(1, (int) config('atutu.pointbid.review_window_days', 30)));
    }

    private function windowClosed(PointBidPrivateTransaction $transaction): bool
    {
        $deadline = $this->deadlineFor($transaction);

        return $deadline !== null && $deadline->isPast();
    }

    private function comment(mixed $value): ?string
    {
        $comment = $value === null ? null : trim((string) $value);

        return $comment === '' ? null : $comment;
    }

    private function refresh(PointBidReview $review): void
    {
        foreach ([(int) $review->reviewer_id, (int) $review->reviewee_id] as $userId) {
            $user = User::query()->find($userId);

            if ($user !== null) {
                $this->trust->recalculate($user);
            }
        }
    }

    private function notify(PointBidReview $review): void
    {
        $this->notifications->notify(
            (int) $review->reviewee_id,
            'pointbid.review_received',
            'You received a PointBid review',
            (string) $review->rating.' out of 5 from '.($review->reviewer?->displayName() ?? 'a member').'.',
            [
                'marketplace_listing_id' => (int) $review->marketplace_listing_id,
                'pointbid_private_transaction_id' => (int) $review->pointbid_private_transaction_id,
                'pointbid_review_id' => (int) $review->id,
            ],
        );
    }
}
