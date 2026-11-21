<?php

namespace App\Modules\PointBid\Services;

use App\Modules\PointBid\Models\PointBidDispute;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Models\PointBidReview;
use App\Modules\PointBid\Models\PointBidTrustScore;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Recomputes the 0-100 trust score shown next to PointBid members. The score is
 * derived, never stored by hand: half a point per closed deal (capped), five per
 * rating point away from neutral and minus five per troublesome dispute.
 */
class TrustScoreService
{
    public function for(User $user): PointBidTrustScore
    {
        return PointBidTrustScore::query()->where('user_id', $user->id)->first()
            ?? $this->recalculate($user);
    }

    public function recalculate(User $user): PointBidTrustScore
    {
        $id = (int) $user->id;

        $reviews = PointBidReview::query()
            ->where('reviewee_id', $id)
            ->where('visibility', PointBidReview::VISIBILITY_PUBLISHED)
            ->get(['id', 'rating']);

        $ratingCount = $reviews->count();
        $average = $ratingCount < 1
            ? 0.0
            : round($reviews->sum('rating') / $ratingCount, 2);

        $deals = PointBidPrivateTransaction::query()
            ->where('status', PointBidPrivateTransaction::STATUS_CONFIRMED)
            ->where(fn (Builder $query) => $query->where('seller_id', $id)->orWhere('buyer_id', $id))
            ->count();

        $disputes = $this->disputeCounts($id);

        $ratingShift = $ratingCount < 1 ? 0 : (int) round(($average - 3) * 5);
        $score = PointBidTrustScore::NEUTRAL
            + $ratingShift
            + min($deals, 20)
            - min($disputes['open'] + $disputes['lost'], 10) * 5;

        return PointBidTrustScore::query()->updateOrCreate(
            ['user_id' => $id],
            [
                'deals' => $deals,
                'rating_count' => $ratingCount,
                'average_rating' => $average,
                'positive_count' => $reviews->filter(fn (PointBidReview $review) => $review->isPositive())->count(),
                'negative_count' => $reviews->filter(fn (PointBidReview $review) => $review->isNegative())->count(),
                'open_disputes' => $disputes['open'],
                'lost_disputes' => $disputes['lost'],
                'score' => max(PointBidTrustScore::MIN, min(PointBidTrustScore::MAX, $score)),
                'recalculated_at' => now(),
            ],
        );
    }

    /**
     * @param  iterable<User>  $users
     */
    public function recalculateMany(iterable $users): int
    {
        $count = 0;

        foreach ($users as $user) {
            $this->recalculate($user);
            $count++;
        }

        return $count;
    }

    /**
     * @return array{open: int, lost: int}
     */
    public function disputeCounts(int $userId): array
    {
        $open = 0;
        $lost = 0;

        PointBidDispute::query()
            ->where(fn (Builder $query) => $query->where('opener_id', $userId)->orWhere('respondent_id', $userId))
            ->cursor()
            ->each(function (PointBidDispute $dispute) use ($userId, &$open, &$lost): void {
                if ($dispute->isOpen()) {
                    $open++;

                    return;
                }

                $sellerId = $dispute->opener_role === PointBidDispute::ROLE_SELLER
                    ? (int) $dispute->opener_id
                    : (int) $dispute->respondent_id;

                $againstSeller = $dispute->resolution === PointBidDispute::RESOLUTION_REFUND_BUYER;
                $againstBuyer = $dispute->resolution === PointBidDispute::RESOLUTION_RELEASE_SELLER;

                if (($againstSeller && $sellerId === $userId) || ($againstBuyer && $sellerId !== $userId)) {
                    $lost++;

                    return;
                }

                if ($dispute->status === PointBidDispute::STATUS_DISMISSED
                    && (int) $dispute->opener_id === $userId) {
                    $lost++;
                }
            });

        return ['open' => $open, 'lost' => $lost];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(User $user): array
    {
        $score = $this->for($user);

        return [
            'user_id' => (int) $user->id,
            'score' => (int) $score->score,
            'tier' => $score->tier(),
            'deals' => (int) $score->deals,
            'rating_count' => (int) $score->rating_count,
            'average_rating' => (float) $score->average_rating,
            'positive_count' => (int) $score->positive_count,
            'negative_count' => (int) $score->negative_count,
            'open_disputes' => (int) $score->open_disputes,
            'lost_disputes' => (int) $score->lost_disputes,
            'recalculated_at' => optional($score->recalculated_at)->toIso8601String(),
        ];
    }
}
