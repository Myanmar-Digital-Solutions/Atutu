<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Publishers;

use App\Modules\Harvest\Contracts\ContentPublisher;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Publishers\Concerns\MapsPayload;
use App\Modules\Harvest\Support\HarvestSlugs;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Harvest\Support\PublishResult;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
 * Writing an approved price.
 *
 * A quote is keyed by commodity, region and day, so re-running the same feed adds
 * a row only for a new day and updates the one it already reported when the
 * number moved. Prices are history here — the chart is built from the rows, not
 * from a single current value — which is why an update says so plainly instead of
 * leaving two lines for the same morning.
 *
 * Master data is the limit. `market_price_items` are what Shop products and Trade
 * products point at, so a new commodity is only created when its category already
 * exists; otherwise the approval fails with a message telling the admin to make
 * the item once, in the place where the catalogue is actually curated.
 */
final class MarketPricePublisher implements ContentPublisher
{
    use MapsPayload;

    public function target(): string
    {
        return HarvestTargets::MARKET_PRICE;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function findExisting(string $externalId, array $payload): ?Model
    {
        $itemId = $this->itemId($payload);
        $region = $this->string($payload, 'region', 40);
        $day = $this->string($payload, 'recorded_on', 10);

        if ($itemId === null || $region === null || $day === null) {
            return null;
        }

        $query = MarketPriceQuote::query()
            ->where('item_id', $itemId)
            ->where('region', $region)
            ->whereDate('recorded_on', $day)
            ->where('source', MarketPriceQuote::SOURCE_HARVEST)
            ->orderBy('id');

        $clock = $this->clock($payload);

        if ($clock !== null) {
            return $query->where('recorded_at', $clock)->first();
        }

        // A clockless feed owns the day's single row, including the ones an earlier
        // version of this publisher wrote before clocks were kept.
        return $query->whereNull('recorded_at')->first();
    }

    public function publish(HarvestItem $item): PublishResult
    {
        $payload = (array) $item->payload;
        $region = $this->string($payload, 'region', 40);
        $price = isset($payload['price']) ? (int) $payload['price'] : 0;
        $sell = isset($payload['sell_price']) ? (int) $payload['sell_price'] : 0;
        $day = $this->string($payload, 'recorded_on', 10);

        if ($region === null || $price <= 0 || $day === null) {
            throw new \RuntimeException('A price needs a region, an amount and a day.');
        }

        if (! $this->isRegion($region)) {
            throw new \RuntimeException("Region [{$region}] is not one the market page can show.");
        }

        $commodity = $this->commodity($payload, $item);
        $clock = $this->clock($payload);
        $fields = array_filter([
            'price' => $price,
            'sell_price' => $sell > 0 ? $sell : null,
            'recorded_at' => $clock,
            'shop_name' => $this->clip($payload['shop_name'] ?? null, 120),
            'latitude' => $payload['latitude'] ?? null,
            'longitude' => $payload['longitude'] ?? null,
            'note' => $this->clip($payload['note'] ?? null, 255),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $existing = $this->findExisting(
            (string) $item->external_id,
            array_merge($payload, ['item_id' => $commodity->id]),
        );

        $when = $clock === null ? $day : $clock;

        if ($existing instanceof MarketPriceQuote) {
            $before = (int) $existing->price;
            $moved = $before !== $price || (int) ($existing->sell_price ?? 0) !== $sell;
            $existing->fill($fields)->save();

            return PublishResult::updated(
                $existing,
                $moved
                    ? $commodity->name.' in '.$region.': '.number_format($before).' → '.number_format($price).' Kyats on '.$when.'.'
                    : $commodity->name.' in '.$region.' still '.number_format($price).' Kyats on '.$when.'.',
            );
        }

        $quote = MarketPriceQuote::create($fields + [
            'item_id' => $commodity->id,
            'region' => $region,
            'recorded_on' => $day,
            'source' => MarketPriceQuote::SOURCE_HARVEST,
            'status' => MarketPriceQuote::STATUS_APPROVED,
            'reviewed_by' => $item->reviewed_by,
            'reviewed_at' => now(),
        ]);

        return PublishResult::created(
            $quote,
            $commodity->name.' in '.$region.' recorded at '
                .($sell > 0 ? number_format($price).' / '.number_format($sell) : number_format($price))
                .' Kyats on '.$when.'.',
        );
    }

    /**
     * The feed's own reading clock, shaped the way the column keeps it.
     *
     * A morning and an afternoon session are two facts about one day, and matching by day
     * alone would have the second overwrite the first.
     *
     * @param  array<string, mixed>  $payload
     */
    private function clock(array $payload): ?string
    {
        $stated = $this->string($payload, 'recorded_at', 25);

        if ($stated === null) {
            return null;
        }

        try {
            return Carbon::parse($stated)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function itemId(array $payload): ?int
    {
        $id = isset($payload['item_id']) ? (int) $payload['item_id'] : 0;

        if ($id > 0) {
            return MarketPriceItem::query()->whereKey($id)->exists() ? $id : null;
        }

        return $this->match($payload)?->id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function commodity(array $payload, HarvestItem $item): MarketPriceItem
    {
        $existing = isset($payload['item_id']) ? MarketPriceItem::find((int) $payload['item_id']) : null;
        $existing ??= $this->match($payload);

        if ($existing !== null) {
            return $existing;
        }

        if (! ($payload['create_item'] ?? false)) {
            throw new \RuntimeException('This price does not name a commodity the app lists.');
        }

        $name = $this->clip($payload['item_name'] ?? $item->title, 120);
        $category = $this->category($payload);

        if ($name === null || $category === null) {
            throw new \RuntimeException(
                'A new commodity needs a name and one of the existing price categories; '
                .'create the item under Market Prices so its unit and category are chosen on purpose.',
            );
        }

        return MarketPriceItem::create(array_filter([
            'category_id' => $category->id,
            'name' => $name,
            'name_myanmar' => $this->clip($payload['item_name_myanmar'] ?? null, 160),
            'unit' => $this->clip($payload['item_unit'] ?? null, 40),
            'unit_myanmar' => $this->clip($payload['item_unit_myanmar'] ?? null, 60),
            'description' => $this->clip($payload['item_description'] ?? null, 255),
            'slug' => HarvestSlugs::unique($name, MarketPriceItem::class, limit: 80),
            'is_active' => true,
            'position' => ((int) MarketPriceItem::query()->max('position')) + 1,
        ], static fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function match(array $payload): ?MarketPriceItem
    {
        $name = $this->clip($payload['item_name'] ?? null, 120);

        if ($name === null) {
            return null;
        }

        return MarketPriceItem::query()->where('is_active', true)
            ->where(static fn ($query) => $query
                ->where('slug', Str::slug($name))
                ->orWhereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->orWhere('name_myanmar', $name))
            ->first();
    }

    /**
     * The price page filters and charts by `market_prices.regions`, so a quote for
     * a town that is not in that list would be stored, approved and never shown.
     */
    private function isRegion(string $region): bool
    {
        foreach ((array) config('market_prices.regions', []) as $row) {
            if (($row['key'] ?? null) === $region) {
                return true;
            }
        }

        return false;
    }

    /**
     * Categories are the team's own grouping, so a feed may only point at one that
     * is already there — by id if it carried one, otherwise by its name.
     *
     * @param  array<string, mixed>  $payload
     */
    private function category(array $payload): ?MarketPriceCategory
    {
        $name = $this->clip($payload['category_name'] ?? null, 80);

        if ($name === null) {
            return null;
        }

        return MarketPriceCategory::query()
            ->where(static fn ($query) => $query
                ->where('slug', Str::slug($name))
                ->orWhereRaw('lower(name) = ?', [mb_strtolower($name)]))
            ->first();
    }
}
