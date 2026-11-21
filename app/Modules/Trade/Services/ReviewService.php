<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeReview;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Post-completion ratings between order participants. Reviews only feed the
 * organization's aggregate rating; they never move money or order state.
 */
class ReviewService
{
    private const REVIEWABLE_STATUSES = [
        TradeOrder::STATUS_DELIVERED,
        TradeOrder::STATUS_ACCEPTED,
        TradeOrder::STATUS_COMPLETED,
    ];

    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, TradeOrder $order, array $attributes): TradeReview
    {
        $this->access->assertCanViewOrder($actor, $order);

        if (! in_array($order->status, self::REVIEWABLE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'order' => ['This order can only be reviewed after delivery.'],
            ]);
        }

        $reviewerOrgId = null;
        $revieweeOrgId = null;

        if ((int) $order->buyer_user_id === (int) $actor->id
            || ($order->buyer_org_id !== null && $this->access->memberForOrg($actor, (int) $order->buyer_org_id) !== null)) {
            $reviewerOrgId = $order->buyer_org_id;
            $revieweeOrgId = $order->seller_org_id;
        } elseif ((int) $order->seller_user_id === (int) $actor->id
            || ($order->seller_org_id !== null && $this->access->memberForOrg($actor, (int) $order->seller_org_id) !== null)) {
            $reviewerOrgId = $order->seller_org_id;
            $revieweeOrgId = $order->buyer_org_id;
        }

        if ($revieweeOrgId === null) {
            throw ValidationException::withMessages([
                'order' => ['This order cannot be reviewed by either party.'],
            ]);
        }

        if (TradeReview::query()
            ->where('order_id', $order->id)
            ->where('reviewer_user_id', $actor->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'order' => ['You have already reviewed this order.'],
            ]);
        }

        $review = DB::transaction(function () use ($actor, $order, $attributes, $reviewerOrgId, $revieweeOrgId): TradeReview {
            $review = TradeReview::query()->create([
                'order_id' => $order->id,
                'reviewer_user_id' => $actor->id,
                'reviewer_org_id' => $reviewerOrgId,
                'reviewee_org_id' => $revieweeOrgId,
                'rating' => (int) $attributes['rating'],
                'quality_rating' => $attributes['quality_rating'] ?? null,
                'communication_rating' => $attributes['communication_rating'] ?? null,
                'shipping_rating' => $attributes['shipping_rating'] ?? null,
                'service_rating' => $attributes['service_rating'] ?? null,
                'body' => $attributes['body'] ?? null,
            ]);

            $this->recalculateRating((int) $revieweeOrgId);
            $this->audit->record($review, 'review.created', $actor, $reviewerOrgId, null, null, null, [
                'order_id' => $order->id,
                'reviewee_org_id' => $revieweeOrgId,
                'rating' => (int) $review->rating,
            ]);

            return $review;
        });

        $this->notifications->notifyMany(
            $this->access->activeUserIds($revieweeOrgId),
            'trade.review_received',
            'New trade review',
            'Order '.$order->number.' received a '.$review->rating.'-star review.',
            ['order_id' => $order->id, 'review_id' => $review->id, 'status' => $order->status],
        );

        return $review;
    }

    public function reply(User $actor, TradeReview $review, string $body): TradeReview
    {
        $review->loadMissing('order');
        $order = $review->order;

        $canReply = $this->access->isAdmin($actor)
            || ($order !== null && $review->reviewee_org_id !== null
                && $this->access->memberForOrg($actor, (int) $review->reviewee_org_id) !== null);

        abort_if(! $canReply, 403, 'Only the reviewed organization can reply to this review.');

        if ($review->replied_at !== null) {
            throw ValidationException::withMessages([
                'review' => ['This review has already been answered.'],
            ]);
        }

        $review->forceFill([
            'reply_body' => $body,
            'replied_by' => $actor->id,
            'replied_at' => now(),
        ])->save();

        $this->audit->record($review, 'review.replied', $actor, $review->reviewee_org_id, null, null, null, [
            'order_id' => $review->order_id,
        ]);

        $this->notifications->notifyMany(
            [(int) $review->reviewer_user_id],
            'trade.review_replied',
            'Review answered',
            'Your trade review received a reply.',
            ['order_id' => $review->order_id, 'review_id' => $review->id],
        );

        return $review->refresh();
    }

    public function hide(User $actor, TradeReview $review, ?string $reason = null): TradeReview
    {
        abort_if(! $this->access->isAdmin($actor), 403, 'Only an admin can moderate reviews.');

        $review->forceFill([
            'is_hidden' => true,
            'hidden_reason' => $reason,
            'hidden_by' => $actor->id,
        ])->save();

        $this->recalculateRating((int) $review->reviewee_org_id);

        $this->audit->record($review, 'review.hidden', $actor, null, null, null, $reason, [
            'order_id' => $review->order_id,
        ]);

        return $review->refresh();
    }

    public function forOrganization(int $organizationId, int $limit = 20): LengthAwarePaginator
    {
        return TradeReview::query()
            ->with(['reviewer', 'reviewerOrg', 'revieweeOrg', 'replier'])
            ->where('reviewee_org_id', $organizationId)
            ->where('is_hidden', false)
            ->latest('id')
            ->paginate(max(1, min(60, $limit)));
    }

    private function recalculateRating(int $organizationId): void
    {
        $stats = TradeReview::query()
            ->where('reviewee_org_id', $organizationId)
            ->where('is_hidden', false)
            ->selectRaw('COUNT(*) as total, AVG(rating) as average')
            ->first();

        TradeOrganization::query()
            ->whereKey($organizationId)
            ->update([
                'rating_avg' => round((float) ($stats->average ?? 0), 2),
                'rating_count' => (int) ($stats->total ?? 0),
            ]);
    }
}
