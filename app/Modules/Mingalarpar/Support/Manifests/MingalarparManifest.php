<?php

namespace App\Modules\Mingalarpar\Support\Manifests;

use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketSavings;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\CurrencyService;

/**
 * The discount card a member shows in a shop.
 *
 * Card tiers and membership plans are flattened onto one rank scale by the platform
 * entitlement service, so a merchant-facing perk never asks twice.
 */
final class MingalarparManifest extends AbstractMiniAppModule
{
    protected string $slug = 'mingalarpar';

    protected string $name = 'Mingalarpar';

    protected string $description = 'Discount cards for dining, shopping and travel.';

    protected string $icon = 'card_membership';

    protected string $color = '#0F766E';

    protected int $position = 12;

    protected string $module = 'Mingalarpar';

    public function __construct(private readonly CurrencyService $currency) {}

    public function provides(): array
    {
        return ['mingalarpar.check', 'mingalarpar.redeem'];
    }

    public function consumes(): array
    {
        return ['notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'mingalarpar', label: 'Mingalarpar'),
            'card' => MiniAppLink::make('card', 'mingalarpar', ['card_id', 'card_number'], label: 'My card'),
            'qr' => MiniAppLink::make('qr', 'mingalarpar-qr', ['card_id', 'card_number'], label: 'Show card'),
            'offer' => MiniAppLink::make('offer', 'mingalarpar-offers', [
                'offer_id',
                'merchant_id',
                'redemption_id',
                'reference',
                'business_id',
            ], label: 'Offer'),
            'history' => MiniAppLink::make('history', 'mingalarpar-history', label: 'Savings history'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('mingalarpar.', 'mingalarpar.card', [
                'card_id',
                'card_number',
                'offer_id',
                'merchant_id',
                'redemption_id',
                'reference',
                'business_id',
            ]),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'offers',
                'Deals',
                MarketOffer::class,
                ['title', 'description', 'terms'],
                'offer',
                'title',
                ['offer_id' => 'id'],
                'description',
                'published',
            ),
        ];
    }

    public function entities(): array
    {
        return ['mingalarpar.card', 'mingalarpar.offer'];
    }

    public function relatedApps(): array
    {
        return ['membership', 'rewards', 'nearby'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $card = MingalarparCard::query()
            ->where('user_id', $user->id)
            ->current()
            ->latest('id')
            ->first();

        if ($card !== null && $card->expires_at !== null) {
            return $this->entry('Until '.$this->dayLabel($card->expires_at), StatusTone::POSITIVE);
        }

        $saved = (int) (MarketSavings::query()->where('user_id', $user->id)->value('lifetime_saved') ?? 0);

        return $saved > 0
            ? $this->entry('Saved '.$this->currency->format($saved, (string) config('mingalarpar.currency', 'MMK')), StatusTone::POSITIVE)
            : null;
    }
}
