<?php

namespace App\Modules\Shorts\Services;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortTip;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\WalletService;

/**
 * What a creator's clips have earned, in one place.
 *
 * Nothing here is estimated: every figure is read out of the wallet ledger and the two
 * Shorts earning tables, so the panel a creator quotes to a sponsor says exactly what
 * their balance says. The public view deliberately shows less — a viewer is told the
 * clip can be tipped and how often it was, not what the creator's income is.
 */
final class ShortEarnings
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly ShortTips $tips,
        private readonly ShortBonuses $bonuses,
    ) {}

    /**
     * The creator's own earnings desk.
     *
     * @return array<string, mixed>
     */
    public function studio(User $creator): array
    {
        $tipsToday = (int) ShortTip::query()
            ->forCreator($creator)
            ->where('created_at', '>=', now()->startOfDay())
            ->sum('net_amount');

        $tipTotal = ShortTip::netFor($creator);
        $bonus = $this->bonuses->summary($creator);

        return [
            'currency' => $bonus['currency'],
            'wallet_balance' => (int) $this->wallets->wallet($creator)->balance,
            'tips' => [
                'earned' => $tipTotal,
                'earned_today' => $tipsToday,
                'count' => ShortTip::query()->forCreator($creator)->count(),
            ],
            'play_bonus' => $bonus,
            'lifetime_earned' => $tipTotal + $bonus['paid'],
            'recent_tips' => $this->tips->receivedBy($creator),
            'terms' => $this->tips->terms(),
            'clips' => Short::query()->fromCreator($creator)->whereNull('hidden_at')->count(),
            'tips_enabled' => ShortTips::enabled(),
            'bonus_enabled' => ShortBonuses::enabled(),
        ];
    }

    /**
     * What a viewer may be told about a creator: that tipping is open, and how much
     * the audience has actually tipped — never the creator's balance.
     *
     * @return array<string, mixed>
     */
    public function publicView(User $creator, int $shortId = 0): array
    {
        if (! ShortTips::enabled()) {
            return ['tips_enabled' => false];
        }

        $terms = $this->tips->terms();

        $counted = ShortTip::query()
            ->forCreator($creator)
            ->when($shortId > 0, fn ($query) => $query->where('short_id', $shortId));

        return [
            'tips_enabled' => true,
            'currency' => $terms['currency'],
            'min' => $terms['min'],
            'max' => $terms['max'],
            'suggested' => self::suggestions($terms['min'], $terms['max']),
            'tips_received' => (int) $counted->count(),
        ];
    }

    /**
     * The tip door printed on one card.
     *
     * Config only, on purpose: a page of eight clips must not cost eight count queries
     * just to say that tipping exists, and a creator never sees a tip button on their
     * own work.
     *
     * @return array<string, mixed>|null
     */
    public static function termsFor(Short $short, ?User $viewer): ?array
    {
        if (! ShortTips::enabled()) {
            return null;
        }

        if ($viewer !== null && (int) $viewer->id === (int) $short->user_id) {
            return null;
        }

        $terms = ShortTips::termsConfig();

        return $terms + ['suggested' => self::suggestions($terms['min'], $terms['max'])];
    }

    /**
     * Three tap-friendly amounts between the floor and the ceiling, rounded to the
     * same step the wallet uses for transfers.
     *
     * @return list<int>
     */
    private static function suggestions(int $min, int $max): array
    {
        return collect([1, 5, 20])
            ->map(fn (int $multiplier): int => (int) round($min * $multiplier / 100) * 100)
            ->map(fn (int $amount): int => min($max, max($min, $amount)))
            ->unique()
            ->values()
            ->all();
    }
}
