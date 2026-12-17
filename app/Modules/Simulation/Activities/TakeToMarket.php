<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Marketplace\Services\MarketplaceService;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * The farmer and the fisherman take what they raised down to the market.
 *
 * Two real records come out of one morning: a Marketplace basket a neighbour buys
 * for cash, and a price report on the market board saying what the trade actually
 * fetched today. The second is why this activity exists — a town whose prices are
 * only ever typed by an administrator is a town pretending — and the report lands
 * pending whenever `market_prices.require_approval` asks for a human before it is
 * published.
 */
class TakeToMarket extends SimActivity
{
    use Townsquare;

    /** @var list<string> */
    private const CROP_WORDS = ['rice', 'paddy', 'vegetable', 'tomato', 'onion', 'potato', 'chilli', 'pumpkin', 'banana', 'egg', 'maize', 'bean'];

    /** @var list<string> */
    private const FISH_WORDS = ['fish', 'prawn', 'shrimp', 'crab', 'squid', 'catfish', 'tilapia', 'mackerel', 'dried fish'];

    public function __construct(
        private readonly MarketplaceService $market,
        private readonly MarketPriceService $prices,
    ) {}

    public function key(): string
    {
        return 'work.farm.market';
    }

    public function title(): string
    {
        return 'take the harvest to market';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'market_prices';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['farmer', 'fisherman'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 90;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 12, Needs::SOCIAL => 4];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .9, 'frugal' => .75];
    }

    /**
     * The market is over by noon.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[5, 12]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 25000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'The basket is already sold.';
        }

        if ($this->goods($citizen, $ctx) === null) {
            return 'Nothing on the price board to sell today.';
        }

        return $this->friend($citizen, $ctx)?->user === null
            ? 'No neighbour at the market.'
            : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $buyer = $this->friend($citizen, $ctx);
        $goods = $this->goods($citizen, $ctx);

        if ($buyer?->user === null || $goods === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'Nobody bought today.');
        }

        $units = $ctx->rng->between('basket-units:'.$citizen->id, 3, 20);
        $price = max(1, $this->unitPrice($goods, $ctx) * $units);
        $area = (string) $citizen->personaValue('home_area', 'Yangon');
        $basket = $units.' '.$goods->unit.' of '.$goods->name;

        $listing = $this->market->create($citizen->user, [
            'title' => ucfirst($basket).' — fresh from the market',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_OTHER,
            'condition' => MarketplaceListing::CONDITION_NEW,
            'price_type' => MarketplaceListing::PRICE_FIXED,
            'price' => $price,
            'description' => 'Raised this season and brought in this morning. Collect in '.$area.'.',
            'location' => $area,
        ]);

        $offer = $this->market->makeOffer($buyer->user, $listing, [
            'amount' => $price,
            'message' => 'I will take the whole basket at your price.',
        ]);

        $this->market->respondToOffer($citizen->user, $offer, MarketplaceOffer::STATUS_ACCEPTED);
        $this->market->updateStatus($listing, MarketplaceListing::STATUS_SOLD);

        // Produce is paid for on the spot, and Marketplace settles off-platform like
        // any other listing, so the takings are counted as cash rather than wallet.
        $citizen->putAsset('cash_in_hand', (int) $citizen->asset('cash_in_hand', 0) + $price);

        $report = $this->prices->submitReport($citizen->user, $goods, [
            'price' => (int) $this->unitPrice($goods, $ctx),
            'shop_name' => $area.' market',
            'note' => 'Sold '.$units.' '.$goods->unit.' at '.$area.' market this morning.',
        ]);

        return ActivityOutcome::acted(
            title: 'sold '.$basket,
            entityType: MarketPriceQuote::class,
            entityId: $report->id,
            counterpartyUserId: $buyer->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -8],
            metadata: [
                'goods' => $goods->name,
                'units' => $units,
                'unit_price' => (int) $this->unitPrice($goods, $ctx),
                'cash_in_hand' => $price,
                'buyer' => $buyer->user->displayName(),
                'quote_status' => $report->status,
            ],
        );
    }

    /**
     * What this grower has to sell, picked from the price board so the goods and
     * the unit of measure come from the platform's own master data.
     */
    private function goods(SimCitizen $citizen, SimContext $ctx): ?MarketPriceItem
    {
        $items = MarketPriceItem::query()->active()->orderBy('id')->limit(120)->get();

        if ($items->isEmpty()) {
            return null;
        }

        $words = (string) $citizen->personaValue('profession') === 'fisherman' ? self::FISH_WORDS : self::CROP_WORDS;

        $own = $items->filter(static function (MarketPriceItem $item) use ($words): bool {
            $name = mb_strtolower((string) $item->name);

            foreach ($words as $word) {
                if (str_contains($name, $word)) {
                    return true;
                }
            }

            return false;
        })->values()->all();

        $pool = $own === [] ? $items->values()->all() : $own;
        $picked = $ctx->rng->pick('goods:'.$citizen->id, $pool);

        return $picked instanceof MarketPriceItem ? $picked : null;
    }

    /**
     * What the item last fetched in this region, or a believable farm-gate figure
     * when the board has nothing for it yet.
     */
    private function unitPrice(MarketPriceItem $item, SimContext $ctx): int
    {
        $last = (int) $item->quotes()
            ->where('status', MarketPriceQuote::STATUS_APPROVED)
            ->orderByDesc('id')
            ->value('price');

        return $last > 0 ? $last : $ctx->rng->between('goods-price:'.$item->id, 400, 4000);
    }
}
