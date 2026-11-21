<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Marketplace\Services\MarketplaceService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * Clearing out the cupboard and selling to a neighbour.
 *
 * Marketplace is deliberately not a wallet module: a public listing settles in hand,
 * off-platform, so this activity moves no ledger money and says so. What it does
 * create is real — a listing, an offer, an accepted sale and a sold stamp — and the
 * cash stays where the platform cannot see it, in `assets.cash_in_hand`.
 */
class SellItem extends SimActivity
{
    use Townsquare;

    /** @var list<array{thing: string, category: string, min: int, max: int}> */
    private const THINGS = [
        ['thing' => 'second-hand phone', 'category' => MarketplaceListing::CATEGORY_PHONES, 'min' => 90000, 'max' => 420000],
        ['thing' => 'desk fan', 'category' => MarketplaceListing::CATEGORY_HOME, 'min' => 15000, 'max' => 60000],
        ['thing' => 'rice cooker', 'category' => MarketplaceListing::CATEGORY_HOME, 'min' => 25000, 'max' => 90000],
        ['thing' => 'motorbike helmet', 'category' => MarketplaceListing::CATEGORY_SPORTS, 'min' => 18000, 'max' => 70000],
        ['thing' => 'TV set-top box', 'category' => MarketplaceListing::CATEGORY_ELECTRONICS, 'min' => 30000, 'max' => 120000],
        ['thing' => 'sewing machine', 'category' => MarketplaceListing::CATEGORY_BUSINESS, 'min' => 60000, 'max' => 240000],
    ];

    public function __construct(private readonly MarketplaceService $market) {}

    public function key(): string
    {
        return 'work.sell';
    }

    public function title(): string
    {
        return 'sell something';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'marketplace';
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 60;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 16, Needs::SOCIAL => 6];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['frugal' => .9, 'social' => .4];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(20000, intdiv((int) $citizen->personaValue('salary', 240000), 8));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Nothing left to sell today.';
        }

        if ($this->friend($citizen, $ctx)?->user === null) {
            return 'Has no neighbour to sell to.';
        }

        $last = $citizen->asset('last_sale_on');

        return $last !== null && $ctx->now->lessThan(\Illuminate\Support\Carbon::parse((string) $last)->addDays(4))
            ? 'Still cleaning out the cupboard.'
            : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $buyer = $this->friend($citizen, $ctx);
        $item = $ctx->rng->pick('thing', self::THINGS);

        if ($buyer?->user === null || $citizen->user === null || $item === null) {
            return ActivityOutcome::skipped($this->title(), 'No one wanted it.');
        }

        $price = $ctx->rng->between('price:'.$citizen->id, (int) $item['min'], (int) $item['max']);
        $area = (string) $citizen->personaValue('home_area', 'Yangon');

        $listing = $this->market->create($citizen->user, [
            'title' => ucfirst($item['thing']).' — barely used',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => $item['category'],
            'condition' => MarketplaceListing::CONDITION_GOOD,
            'price_type' => MarketplaceListing::PRICE_FIXED,
            'price' => $price,
            'description' => 'Selling my '.$item['thing'].'. Works, minor marks. Collect in '.$area.' or I can bring it to you.',
            'location' => $area,
        ]);

        $offer = $this->market->makeOffer($buyer->user, $listing, [
            'amount' => $price,
            'message' => 'I will take it at your price if it is still going.',
        ]);

        $this->market->respondToOffer($citizen->user, $offer, MarketplaceOffer::STATUS_ACCEPTED);
        $this->market->updateStatus($listing, MarketplaceListing::STATUS_SOLD);

        // Cash for a public Marketplace sale changes hands outside the ledger, so it
        // is tracked on the citizen instead of moving through their wallet.
        $citizen->putAsset('cash_in_hand', (int) $citizen->asset('cash_in_hand', 0) + $price);
        $citizen->putAsset('last_sale_on', $ctx->now->toDateString());

        return ActivityOutcome::acted(
            title: 'sold '.$item['thing'],
            entityType: MarketplaceListing::class,
            entityId: $listing->id,
            counterpartyUserId: $buyer->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'subject' => $item['thing'],
                'cash_in_hand' => $price,
                'buyer' => $buyer->user->displayName(),
            ],
        );
    }
}
