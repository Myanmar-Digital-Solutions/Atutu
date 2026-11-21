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
 * A painter paints a canvas and sells it to a neighbour.
 *
 * Making the work is the point — the listing describes a freshly painted piece,
 * not a cupboard clearance — and the money settles in hand exactly like any other
 * Marketplace sale, because public listings change hands off-platform.
 */
class SellArtwork extends SimActivity
{
    use Townsquare;

    /** @var list<array{subject: string, medium: string, size: string, min: int, max: int}> */
    private const PIECES = [
        ['subject' => 'Shwedagon at dusk', 'medium' => 'acrylic on canvas', 'size' => '60x90 cm', 'min' => 120000, 'max' => 320000],
        ['subject' => 'Inle fisherman', 'medium' => 'watercolour', 'size' => '40x60 cm', 'min' => 60000, 'max' => 180000],
        ['subject' => 'U Bein bridge', 'medium' => 'oil on canvas', 'size' => '80x120 cm', 'min' => 180000, 'max' => 420000],
        ['subject' => 'monsoon street', 'medium' => 'watercolour', 'size' => '30x40 cm', 'min' => 45000, 'max' => 120000],
        ['subject' => 'monk collecting alms', 'medium' => 'oil on canvas', 'size' => '50x70 cm', 'min' => 100000, 'max' => 260000],
        ['subject' => 'Bagan temple plain', 'medium' => 'acrylic on canvas', 'size' => '70x100 cm', 'min' => 140000, 'max' => 360000],
    ];

    public function __construct(private readonly MarketplaceService $market) {}

    public function key(): string
    {
        return 'work.art.sell';
    }

    public function title(): string
    {
        return 'paint and sell a canvas';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'marketplace';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['painter'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 150;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 14, Needs::SOCIAL => 4, Needs::LEISURE => 6];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['curious' => .9, 'social' => .4];
    }

    public function hours(): array
    {
        return [[8, 19]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(45000, intdiv((int) $citizen->personaValue('salary', 400000), 6));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'One canvas a day is the pace.';
        }

        if ($this->friend($citizen, $ctx)?->user === null) {
            return 'Has no neighbour who buys art.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $buyer = $this->friend($citizen, $ctx);
        $piece = $ctx->rng->pick('piece', self::PIECES);

        if ($buyer?->user === null || $citizen->user === null || $piece === null) {
            return ActivityOutcome::skipped($this->title(), 'No one wanted a painting today.');
        }

        $price = $ctx->rng->between('artprice:'.$citizen->id, (int) $piece['min'], (int) $piece['max']);
        $area = (string) $citizen->personaValue('home_area', 'Yangon');

        $listing = $this->market->create($citizen->user, [
            'title' => ucfirst((string) $piece['subject']).' — original '.$piece['medium'],
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_OTHER,
            'condition' => MarketplaceListing::CONDITION_NEW,
            'price_type' => MarketplaceListing::PRICE_FIXED,
            'price' => $price,
            'description' => 'Painted this week: '.$piece['subject'].', '.$piece['medium'].', '
                .$piece['size'].'. Signed. View or collect in '.$area.', frames available on request.',
            'location' => $area,
        ]);

        $offer = $this->market->makeOffer($buyer->user, $listing, [
            'amount' => $price,
            'message' => 'This one speaks to me — I will take it at your asking price.',
        ]);

        $this->market->respondToOffer($citizen->user, $offer, MarketplaceOffer::STATUS_ACCEPTED);
        $this->market->updateStatus($listing, MarketplaceListing::STATUS_SOLD);

        $citizen->putAsset('cash_in_hand', (int) $citizen->asset('cash_in_hand', 0) + $price);

        return ActivityOutcome::acted(
            title: 'painted and sold "'.$piece['subject'].'"',
            entityType: MarketplaceListing::class,
            entityId: $listing->id,
            counterpartyUserId: $buyer->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'subject' => $piece['subject'],
                'medium' => $piece['medium'],
                'size' => $piece['size'],
                'cash_in_hand' => $price,
                'buyer' => $buyer->user->displayName(),
            ],
        );
    }
}
