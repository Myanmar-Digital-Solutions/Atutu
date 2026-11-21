<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Users\Models\User;

/**
 * Resolves a member's standing once, from whichever system grants it.
 *
 * Mini apps ask for an entitlement instead of reaching into the Mingalarpar or
 * Memberships modules, so the two tier systems can converge without every screen
 * being rewritten a second time.
 */
class EntitlementService
{
    public function for(User $user): Entitlement
    {
        $candidates = array_filter([$this->fromCard($user), $this->fromMembership($user)]);

        if ($candidates === []) {
            return Entitlement::none();
        }

        usort($candidates, static fn (Entitlement $a, Entitlement $b): int => [$b->rank, $b->holds() ? 1 : 0] <=> [$a->rank, $a->holds() ? 1 : 0]);

        return $candidates[0];
    }

    /**
     * The best card or plan that reaches the requested standing.
     */
    public function reaches(User $user, int $minimumRank): bool
    {
        return $this->for($user)->reaches($minimumRank);
    }

    private function fromCard(User $user): ?Entitlement
    {
        $card = MingalarparCard::query()
            ->where('user_id', $user->id)
            ->current()
            ->with('tier')
            ->get()
            ->sortByDesc(fn (MingalarparCard $model): int => (int) ($model->tier?->rank ?? 0))
            ->first();

        if ($card === null) {
            return null;
        }

        $tier = $card->tier;

        return Entitlement::make(
            Entitlement::SOURCE_CARD,
            (string) ($tier?->key ?? 'card'),
            (string) ($tier?->name ?? 'Mingalarpar member'),
            (int) ($tier?->rank ?? 0),
            $card->expires_at,
            array_filter([
                'card_number' => $card->card_number ?? null,
                'discount_percent' => $tier?->discount_percent,
                'max_discount' => $tier?->max_discount,
                'perks' => $tier?->perks,
            ]),
        );
    }

    private function fromMembership(User $user): ?Entitlement
    {
        $subscription = MembershipSubscription::query()
            ->where('user_id', $user->id)
            ->current()
            ->with('plan')
            ->latest('id')
            ->first();

        if ($subscription === null) {
            return null;
        }

        /** @var MembershipPlan|null $plan */
        $plan = $subscription->plan;

        return Entitlement::make(
            Entitlement::SOURCE_MEMBERSHIP,
            (string) ($plan?->slug ?? 'membership'),
            (string) ($plan?->name ?? 'Member'),
            (int) ($plan?->tier_level ?? 0),
            $subscription->ends_at,
            array_filter([
                'billing_cycle' => $subscription->billing_cycle ?? null,
                'points_multiplier' => $plan?->points_multiplier,
                'free_shipping' => $plan?->free_shipping,
                'perks' => $plan?->perks,
            ]),
        );
    }
}
