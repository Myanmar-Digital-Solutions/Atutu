<?php

namespace App\Modules\MarketPrices\Support\Manifests;

use App\Modules\MarketPrices\Models\MarketPriceAlert;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Crowdsourced daily prices for everyday goods.
 */
final class MarketPricesManifest extends AbstractMiniAppModule
{
    protected string $slug = 'market-prices';

    protected string $name = 'Market Prices';

    protected string $description = 'မြန်မာရွှေ၊ ထိုင်းရွှေ၊ ကမ္ဘာ့ရွှေ၊ ငွေလဲနှုန်း၊ လောင်စာဆီနှင့် နေ့စဉ်ပစ္စည်းဈေးများ — ဈေးတစ်ခုစီတွင် အတက်အကျ၊ ဈေးမှတ်တမ်းနှင့် သတိပေးချက်။';

    protected string $icon = 'price_check';

    protected string $color = '#65A30D';

    protected int $position = 36;

    protected string $module = 'MarketPrices';

    /**
     * A searched price list and one item's history: both are the shapes the kernel's page
     * renderer already draws, so the screens travel as a released spec instead of a build.
     */
    protected string $delivery = BundleTier::SDUI;

    public function __construct(
        private readonly MarketPriceService $prices,
        private readonly LocationResolver $locations,
    ) {}

    public function provides(): array
    {
        return ['market-prices.quote'];
    }

    public function consumes(): array
    {
        return ['notifications.send', 'rewards.award'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'prices', label: 'Market Prices'),
            'item' => MiniAppLink::make('item', 'prices', ['id', 'item_id'], label: 'Price history'),
            'alerts' => MiniAppLink::make('alerts', 'prices', ['alert_id'], 'My alerts'),
            'watch' => MiniAppLink::make('watch', 'prices', ['region'], 'Watch list'),
            'convert' => MiniAppLink::make('convert', 'prices', label: 'Currency converter'),
            'scan' => MiniAppLink::make('scan', 'price-scan', ['region'], 'Scan a price'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'items',
                'Market prices',
                MarketPriceItem::class,
                ['name', 'name_myanmar', 'keywords'],
                'item',
                'name',
                ['item_id' => 'id'],
                'unit',
                'active',
            ),
        ];
    }

    public function entities(): array
    {
        return ['market_price.quote'];
    }

    public function relatedApps(): array
    {
        return ['trade', 'shop', 'nearby'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $alerts = MarketPriceAlert::query()->where('user_id', $user->id)->active()->count();

        if ($alerts > 0) {
            return $this->entry($this->count($alerts, 'alert'), StatusTone::INFO);
        }

        $latest = $this->latestReferencePrice($user);

        if ($latest === null) {
            return null;
        }

        [$item, $price, $daysOld, $change] = $latest;

        $label = $item->name.' '.$this->shortPrice($price);

        // The move is the reason a member opens the tile at all; the age only matters
        // when the number is not from today.
        if (abs($change) >= 0.1) {
            $label .= ' '.($change > 0 ? '↑' : '↓').number_format(abs($change), 1).'%';
        }

        if ($daysOld > 0) {
            $label .= ' · '.$daysOld.'d';
        }

        return $this->entry($label, match (true) {
            $daysOld === 0 => StatusTone::POSITIVE,
            $daysOld <= 2 => StatusTone::NEUTRAL,
            default => StatusTone::WARNING,
        });
    }

    /**
     * Fuel and gold are the prices members check daily, so they stand in for the
     * catalogue: diesel for the commute, Myanmar gold for the jeweller's counter. A
     * missing quote for today is not a missing price — the latest approved one is shown
     * with its age instead of hiding the tile line.
     *
     * @return array{0: MarketPriceItem, 1: int, 2: int, 3: float}|null
     */
    private function latestReferencePrice(User $user): ?array
    {
        $order = ['diesel', 'octane-92', 'gold-16-pe', 'gold-24k'];

        $item = MarketPriceItem::query()
            ->active()
            ->whereIn('slug', $order)
            ->get()
            ->sortBy(fn (MarketPriceItem $candidate): int => (int) array_search($candidate->slug, $order, true))
            ->first();

        if ($item === null) {
            return null;
        }

        $latest = $this->prices->latestMap([$item->id], $this->regionFor($user))[$item->id] ?? null;
        $price = $latest['price'] ?? null;

        if ($price === null) {
            return null;
        }

        $daysOld = isset($latest['updated_on'])
            ? max(0, (int) abs(Carbon::parse($latest['updated_on'])->startOfDay()->diffInDays(today())))
            : 0;

        return [$item, (int) $price, $daysOld, (float) ($latest['change_percent'] ?? 0)];
    }

    private function regionFor(User $user): string
    {
        $city = Str::lower((string) $this->locations->cityForUser($user));
        $keys = array_column($this->prices->regions(), 'key');

        return in_array($city, $keys, true)
            ? $city
            : (string) config('market_prices.default_region', 'yangon');
    }

    private function shortPrice(int $amount): string
    {
        $label = Money::label((string) config('market_prices.currency', 'MMK'));

        if ($amount >= 1_000_000) {
            return rtrim(rtrim(number_format($amount / 1_000_000, 2, '.', ''), '0'), '.').'M '.$label;
        }

        return number_format($amount).' '.$label;
    }
}
