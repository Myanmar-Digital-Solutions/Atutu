<?php

namespace App\Modules\Mingalarpar\Services;

use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class MarketEligibilityService
{
    /**
     * @return array{
     *     eligible: bool,
     *     reasons: list<string>,
     *     card: MingalarparCard|null,
     *     tier: MingalarparTier|null,
     *     membership: MembershipSubscription|null,
     *     used_by_member: int,
     *     remaining_for_member: int|null,
     *     remaining_total: int|null
     * }
     */
    public function evaluate(User $user, MarketOffer $offer): array
    {
        $reasons = [];
        $offer->loadMissing('merchant');

        if (! $offer->isAvailable()) {
            $reasons[] = 'offer_not_available';
        }

        if ($offer->merchant === null || ! $offer->merchant->isApproved()) {
            $reasons[] = 'merchant_not_approved';
        }

        $card = $this->currentCard($user);
        $tier = $card?->tier;
        $membership = null;

        if ($offer->requires_membership && $card === null) {
            $membership = $this->currentMembership($user);

            if ($membership === null) {
                $reasons[] = 'membership_required';
            }
        }

        if ($offer->min_tier_rank > 0 && ($tier === null || (int) $tier->rank < $offer->min_tier_rank)) {
            $reasons[] = 'membership_tier_too_low';
        }

        $usedByMember = MarketRedemption::query()
            ->where('user_id', $user->id)
            ->where('offer_id', $offer->id)
            ->whereIn('status', MarketRedemption::COUNTED_STATUSES)
            ->count();

        $remainingForMember = $offer->per_member_limit === null || (int) $offer->per_member_limit <= 0
            ? null
            : max(0, (int) $offer->per_member_limit - $usedByMember);

        if ($remainingForMember !== null && $remainingForMember === 0) {
            $reasons[] = 'redemption_limit_reached';
        }

        $usedTotal = MarketRedemption::query()
            ->where('offer_id', $offer->id)
            ->whereIn('status', MarketRedemption::COUNTED_STATUSES)
            ->count();

        $remainingTotal = $offer->max_redemptions === null
            ? null
            : max(0, (int) $offer->max_redemptions - $usedTotal);

        if ($remainingTotal !== null && $remainingTotal === 0) {
            $reasons[] = 'offer_sold_out';
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => array_values(array_unique($reasons)),
            'card' => $card,
            'tier' => $tier,
            'membership' => $membership,
            'used_by_member' => $usedByMember,
            'remaining_for_member' => $remainingForMember,
            'remaining_total' => $remainingTotal,
        ];
    }

    /**
     * @param  array<string, mixed>  $evaluation
     */
    public function assertEligible(array $evaluation): void
    {
        if ($evaluation['eligible']) {
            return;
        }

        throw ValidationException::withMessages([
            'offer' => array_map(
                fn (string $reason) => $this->messageFor($reason),
                $evaluation['reasons'],
            ),
        ]);
    }

    public function currentCard(User $user): ?MingalarparCard
    {
        return $this->currentCards($user)->first();
    }

    /**
     * @return Collection<int, MingalarparCard>
     */
    public function currentCards(User $user): Collection
    {
        return MingalarparCard::query()
            ->where('user_id', $user->id)
            ->current()
            ->with('tier')
            ->get()
            ->sortByDesc(fn (MingalarparCard $card): int => (int) ($card->tier?->rank ?? 0))
            ->values();
    }

    private function currentMembership(User $user): ?MembershipSubscription
    {
        if (! config('mingalarpar.market.accept_atutu_membership', true)) {
            return null;
        }

        return MembershipSubscription::query()
            ->with('plan:id,name')
            ->current()
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();
    }

    private function messageFor(string $reason): string
    {
        return match ($reason) {
            'offer_not_available' => 'This offer is not available right now.',
            'merchant_not_approved' => 'This merchant is not currently accepting Mingalarpar redemptions.',
            'membership_required' => 'An active Mingalarpar card or Atutu membership is required.',
            'membership_tier_too_low' => 'Your Mingalarpar card tier is too low for this offer.',
            'redemption_limit_reached' => 'You have already redeemed this offer the maximum number of times.',
            'offer_sold_out' => 'This offer has reached its redemption limit.',
            default => 'This offer cannot be redeemed.',
        };
    }
}
